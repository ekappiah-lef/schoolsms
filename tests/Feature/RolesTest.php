<?php

namespace Tests\Feature;

use App\Support\Navigation;
use App\Support\Permissions;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Roles and permissions: every page belongs to a permission, and turning one off or to view only takes effect. */
class RolesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        Permissions::forget();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        Permissions::forget();
        \App\Support\SchoolConfig::flush();
        parent::tearDown();
    }

    protected function user(string $type): User
    {
        $u = User::where('user_type', $type)->first();
        $this->assertNotNull($u, "The seeded database has no $type user.");

        return $u;
    }

    protected function limit(string $base, array $set): void
    {
        DB::table('roles')->where(['base' => $base, 'builtin' => 1])->update(['permissions' => json_encode($set)]);
        Permissions::forget();
    }

    protected function menu(): array
    {
        return collect(Navigation::build())->flatMap(function ($s) {
            return collect($s['items'] ?? [])->flatMap(function ($i) { return array_merge([$i['label']], collect($i['children'] ?? [])->pluck('label')->all()); });
        })->all();
    }

    public function testEveryPageBelongsToAPermission()
    {
        $unmapped = [];
        foreach (app('router')->getRoutes() as $r) {
            $n = $r->getName();
            if (!$n || preg_match('/^(control\.|ignition\.|api\.|sanctum\.)/', $n)) continue;
            if (Permissions::keyFor($n) === null && !in_array($n, Permissions::ALWAYS, true)) $unmapped[] = $n;
        }
        $this->assertSame([], $unmapped, 'Add these routes to Permissions::AREAS or ALWAYS.');
        foreach (Permissions::AREAS as $a) foreach ($a[1] as $p) foreach ($p[1] as $n) {
            $this->assertTrue(app('router')->getRoutes()->hasNamedRoute($n), "Permissions lists a route that does not exist: $n");
        }
    }

    public function testBuiltInRolesExistAndChangeNothing()
    {
        foreach (array_keys(Permissions::NAMES) as $base) {
            $this->assertTrue(DB::table('roles')->where(['base' => $base, 'builtin' => 1])->exists(), "No built-in $base role.");
        }
        $admin = $this->user('admin');
        foreach (Permissions::all() as $k) $this->assertSame('full', Permissions::level($k, $admin));
        $this->actingAs($admin)->get('/finance')->assertOk();
    }

    public function testTurnedOffPageIsRefusedAndLeavesTheMenu()
    {
        $acc = $this->user('accountant');
        $this->actingAs($acc);
        $this->assertContains('Finance configuration', $this->menu());
        $this->limit('accountant', ['finance.config' => 'off']);

        $this->assertNotContains('Finance configuration', $this->menu());
        $this->assertContains('Student payments', $this->menu());
        $this->get(route('finance.config'))->assertRedirect(route('dashboard'));
        $this->get(route('finance.dashboard'))->assertOk();
    }

    public function testViewOnlyOpensThePageButRefusesChanges()
    {
        $acc = $this->user('accountant');
        $this->limit('accountant', ['finance.sales' => 'view']);
        $this->actingAs($acc)->get(route('finance.sales'))->assertOk();
        $this->actingAs($acc)->postJson(route('finance.sales.items.store'), ['name' => 'Pen'])->assertStatus(403)->assertJson(['ok' => false]);
    }

    public function testViewOnlyStillOpensSheetsSentWithPost()
    {
        $this->assertTrue(Permissions::allows('marks.selector', 'POST', $this->user('teacher')));
        $this->limit('teacher', ['exams.marks' => 'view']);
        $t = $this->user('teacher');
        $this->assertTrue(Permissions::allows('marks.selector', 'POST', $t));
        $this->assertFalse(Permissions::allows('marks.update', 'PUT', $t));
        $this->assertTrue(Permissions::allows('marks.manage', 'GET', $t));
    }

    public function testStoresRoleSeesOnlySalesInFinance()
    {
        $sa = $this->user('super_admin');
        $acc = $this->user('accountant');
        $id = $this->actingAs($sa)->postJson(route('roles.store'), ['name' => 'Stores', 'base' => 'accountant'])->assertOk()->json('id');
        $off = collect(Permissions::reach('accountant'))->reject(function ($k) { return $k === 'finance.sales'; })->mapWithKeys(function ($k) { return [$k => 'off']; })->all();
        $this->actingAs($sa)->putJson(route('roles.update', $id), ['name' => 'Stores', 'permissions' => json_encode($off)])->assertOk()->assertJson(['ok' => true]);
        $this->actingAs($sa)->postJson(route('roles.members.add', $id), ['users' => (string) $acc->id])->assertOk();
        $this->assertSame((int) $id, (int) $acc->fresh()->role_id);
        Permissions::forget();

        $acc = $acc->fresh();
        $this->actingAs($acc);
        $menu = $this->menu();
        $this->assertContains('Sales & inventory', $menu);
        foreach (['Student payments', 'Fee setup', 'Finance dashboard', 'All students'] as $gone) $this->assertNotContains($gone, $menu);
        $this->get(route('finance.sales'))->assertOk();
        $this->get(route('payments.manage'))->assertRedirect(route('dashboard'));

        // Back to the plain accountant role.
        $this->actingAs($sa)->deleteJson(route('roles.members.remove', $id), ['user' => $acc->id])->assertOk();
        Permissions::forget();
        $this->assertNull($acc->fresh()->role_id);
        $this->actingAs($acc->fresh())->get(route('payments.manage'))->assertOk();
    }

    public function testSuperAdminRoleIsLockedAndAdminsKeepThisPage()
    {
        $sa = $this->user('super_admin');
        $saRole = DB::table('roles')->where(['base' => 'super_admin', 'builtin' => 1])->value('id');
        $this->actingAs($sa)->putJson(route('roles.update', $saRole), ['permissions' => json_encode(['finance.dashboard' => 'off'])])->assertJson(['ok' => false]);

        // Only the super admin limits admins; even then, nothing locks the super admin out.
        $admin = $this->user('admin');
        $adminRole = DB::table('roles')->where(['base' => 'admin', 'builtin' => 1])->value('id');
        $this->actingAs($admin)->putJson(route('roles.update', $adminRole), ['permissions' => json_encode(['roles' => 'off'])])->assertJson(['ok' => false]);
        $this->actingAs($admin)->postJson(route('roles.store'), ['name' => 'Deputy', 'base' => 'admin'])->assertStatus(422);
        $this->actingAs($sa)->get(route('roles.index'))->assertOk();
    }

    public function testRolesPageIsForAdminsOnly()
    {
        $this->actingAs($this->user('admin'))->get(route('roles.index'))->assertOk();
        $this->actingAs($this->user('admin'));
        $this->assertContains('Roles and permissions', $this->menu());
        $this->actingAs($this->user('teacher'))->get(route('roles.index'))->assertRedirect();
        $this->actingAs($this->user('accountant'))->get(route('roles.index'))->assertRedirect();
    }

    public function testChangingUserTypeLeavesTheSchoolRole()
    {
        $sa = $this->user('super_admin');
        $t = $this->user('teacher');
        $id = DB::table('roles')->insertGetId(['name' => 'Junior', 'base' => 'teacher', 'builtin' => 0, 'permissions' => '{}']);
        DB::table('users')->where('id', $t->id)->update(['role_id' => $id]);
        $hod = DB::table('user_types')->where('title', 'academic_head')->first();
        $base = ['name' => $t->name, 'gender' => $t->gender ?: 'Male', 'address' => $t->address ?: 'Some address here', 'state_id' => $t->state_id ?: 1, 'nal_id' => $t->nal_id ?: 1];
        $this->actingAs($sa)->put(route('users.update', \App\Helpers\Qs::hash($t->id)), $base + ['user_type' => \App\Helpers\Qs::hash($hod->id)])->assertOk();
        $this->assertNull($t->fresh()->role_id);
    }
}
