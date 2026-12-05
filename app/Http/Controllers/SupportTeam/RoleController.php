<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Controllers\Controller;
use App\Support\Permissions;
use App\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Settings → Roles and permissions. Admins can narrow the built-in roles (not admin or super admin).
 * Only the super admin makes school roles, fills them, changes the admin role and deletes roles, because a
 * member of a school role works at admin level for whatever is ticked.
 */
class RoleController extends Controller
{
    /** Staff who can be put in a school role. */
    const STAFF = ['admin', 'academic_admin', 'academic_head', 'teacher', 'accountant', 'librarian', 'non_teaching'];

    public function __construct()
    {
        $this->middleware('teamAdmin');
    }

    public function index()
    {
        return Inertia::render('Settings/Roles', $this->props());
    }

    /** The roles page's data (also sent to the Control Centre). */
    public function props(): array
    {
        $sa = Qs::userIsSuperAdmin();
        $roles = DB::table('roles')->orderByDesc('builtin')->orderBy('id')->get();
        $users = User::whereIn('user_type', array_keys(Permissions::NAMES))->orderBy('name')->get(['id', 'name', 'username', 'user_type', 'role_id', 'role_from']);
        $custom = $roles->where('builtin', 0)->pluck('id')->map(function ($v) { return (int) $v; })->all();

        return [
            'areas' => collect(Permissions::AREAS)->map(function ($a, $key) {
                return ['key' => $key, 'label' => $a[0], 'items' => collect($a[1])->map(function ($p, $k) { return ['key' => $k, 'label' => $p[0]]; })->values()];
            })->values(),
            'tickable' => Permissions::tickable(),
            'canManage' => $sa,
            'roles' => $roles->map(function ($r) use ($users, $custom, $sa) {
                $set = (array) json_decode((string) $r->permissions, true);
                $reach = $r->builtin ? Permissions::reach($r->base) : Permissions::tickable();
                $members = $users->filter(function ($u) use ($r, $custom) {
                    return $r->builtin ? $u->user_type === $r->base && !in_array((int) $u->role_id, $custom, true) : (int) $u->role_id === (int) $r->id;
                });
                return [
                    'id' => $r->id, 'name' => $r->name, 'builtin' => (bool) $r->builtin,
                    'editable' => !($r->builtin && $r->base === 'super_admin') && ($sa || ($r->builtin && $r->base !== 'admin')),
                    'deletable' => $sa && !($r->builtin && $r->base === 'super_admin'),
                    'reach' => $reach,
                    'ticked' => array_values(array_filter($reach, function ($k) use ($r, $set) {
                        return $r->builtin ? ($set[$k] ?? 'full') !== 'off' : in_array($set[$k] ?? 'off', ['full', 'view'], true);
                    })),
                    'members' => $members->map(function ($u) { return ['id' => $u->id, 'name' => $u->name, 'username' => $u->username]; })->values(),
                ];
            })->values(),
            'staff' => $sa ? $users->filter(function ($u) { return in_array($u->role_from ?: $u->user_type, self::STAFF, true); })->where('id', '!=', Auth::id())
                ->map(function ($u) { return ['value' => (string) $u->id, 'label' => $u->name]; })->values() : [],
            'urls' => ['store' => route('roles.store'), 'update' => route('roles.update', ':id'), 'destroy' => route('roles.destroy', ':id'),
                'add' => route('roles.members.add', ':id'), 'remove' => route('roles.members.remove', ':id')],
        ];
    }

    public function store(Request $req)
    {
        if (!Qs::userIsSuperAdmin()) return Qs::json('Only the super admin can create roles.', false);
        $d = $req->validate(['name' => 'required|string|max:60|unique:roles,name']);
        $id = DB::table('roles')->insertGetId(['name' => trim($d['name']), 'base' => 'admin', 'builtin' => 0, 'permissions' => $this->granted($req), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'msg' => 'Role created.', 'id' => $id]);
    }

    public function update(Request $req, $id)
    {
        $role = DB::table('roles')->where('id', $id)->first();
        abort_unless($role, 404);
        if ($role->builtin && $role->base === 'super_admin') return Qs::json('The super admin role cannot be changed.', false);
        if (($role->base === 'admin' || !$role->builtin) && !Qs::userIsSuperAdmin()) return Qs::json('Only the super admin can change this role.', false);

        if ($role->builtin) {
            // Built-in: what is not ticked is turned off. Whoever edits roles keeps this page.
            $off = array_values(array_diff(Permissions::reach($role->base), $this->ticks($req), $this->isOwnRole($role) ? ['roles'] : []));
            DB::table('roles')->where('id', $role->id)->update(['permissions' => json_encode((object) array_fill_keys($off, 'off')), 'updated_at' => now()]);
        } else {
            DB::table('roles')->where('id', $role->id)->update(['permissions' => $this->granted($req), 'updated_at' => now()]);   // the name is kept
        }
        Permissions::forget();

        return Qs::jsonUpdateOk();
    }

    /** Delete a role. A school role's members go back to what they were before; a built-in role must have no one. */
    public function destroy($id)
    {
        if (!Qs::userIsSuperAdmin()) return Qs::json('Only the super admin can delete roles.', false);
        $role = DB::table('roles')->where('id', $id)->first();
        abort_unless($role, 404);
        if ($role->builtin && $role->base === 'super_admin') return Qs::json('The super admin role cannot be deleted.', false);
        if ($role->builtin && User::where('user_type', $role->base)->whereNull('role_id')->exists()) return Qs::json('Move the people in this role to another role first.', false);
        DB::transaction(function () use ($role) {
            foreach (User::where('role_id', $role->id)->get() as $u) $this->leave($u);
            DB::table('roles')->where('id', $role->id)->delete();
        });
        Permissions::forget();

        return Qs::json('Role deleted.', true);
    }

    public function addMembers(Request $req, $id)
    {
        if (!Qs::userIsSuperAdmin()) return Qs::json('Only the super admin can add people to roles.', false);
        $role = DB::table('roles')->where(['id' => $id, 'builtin' => 0])->first();
        abort_unless($role, 404);
        $ids = collect(explode(',', (string) $req->input('users')))->map(function ($v) { return (int) $v; })->filter()->reject(function ($v) { return $v === (int) Auth::id(); });
        $users = User::whereIn('id', $ids)->get()->filter(function ($u) { return in_array($u->role_from ?: $u->user_type, self::STAFF, true); });

        DB::transaction(function () use ($users, $role) {
            foreach ($users as $u) {
                DB::table('users')->where('id', $u->id)->update(['role_from' => $u->role_from ?: $u->user_type, 'user_type' => 'admin', 'role_id' => $role->id]);
            }
        });
        Permissions::forget();

        return Qs::json($users->count() === 1 ? '1 person added.' : $users->count().' people added.', true);
    }

    public function removeMember(Request $req, $id)
    {
        if (!Qs::userIsSuperAdmin()) return Qs::json('Only the super admin can remove people from roles.', false);
        if ($u = User::where(['id' => (int) $req->input('user'), 'role_id' => $id])->first()) $this->leave($u);
        Permissions::forget();

        return Qs::json('Removed from the role.', true);
    }

    /** Back to the user type they had before joining a school role. */
    protected function leave(User $u): void
    {
        DB::table('users')->where('id', $u->id)->update(['user_type' => $u->role_from ?: $u->user_type, 'role_id' => null, 'role_from' => null]);
    }

    protected function ticks(Request $req): array
    {
        return array_values(array_intersect(Permissions::all(), array_map('trim', explode(',', (string) $req->input('permissions')))));
    }

    /** A school role's permissions: what is ticked (never the super admin pages). */
    protected function granted(Request $req): string
    {
        return json_encode((object) array_fill_keys(array_values(array_intersect($this->ticks($req), Permissions::tickable())), 'full'));
    }

    protected function isOwnRole($role): bool
    {
        $u = Auth::user();

        return (int) $u->role_id === (int) $role->id || (!$u->role_id && $role->builtin && $role->base === $u->user_type);
    }
}
