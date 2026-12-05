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
 * Settings → Roles and permissions (admins). Built-in roles can be limited; a school's own roles are based on a
 * built-in one (a member keeps that user type) and can only be limited further.
 */
class RoleController extends Controller
{
    /** Roles a school role can be based on (staff only). */
    const BASES = ['admin', 'academic_admin', 'academic_head', 'teacher', 'accountant', 'librarian', 'non_teaching'];

    public function __construct()
    {
        $this->middleware('teamAdmin');
    }

    public function index()
    {
        Permissions::seed();
        $roles = DB::table('roles')->orderByDesc('builtin')->orderBy('id')->get();
        $users = User::whereIn('user_type', array_keys(Permissions::NAMES))->orderBy('name')->get(['id', 'name', 'username', 'user_type', 'role_id']);

        return Inertia::render('Settings/Roles', [
            'areas' => collect(Permissions::AREAS)->map(function ($a, $key) {
                return ['key' => $key, 'label' => $a[0], 'items' => collect($a[1])->map(function ($p, $k) { return ['key' => $k, 'label' => $p[0]]; })->values()];
            })->values(),
            'roles' => $roles->map(function ($r) use ($users) {
                $members = $users->filter(function ($u) use ($r) {
                    return $r->builtin ? $u->user_type === $r->base && !$this->custom($u->role_id) : (int) $u->role_id === (int) $r->id;
                });
                return [
                    'id' => $r->id, 'name' => $r->name, 'base' => $r->base, 'base_name' => Permissions::NAMES[$r->base] ?? $r->base, 'builtin' => (bool) $r->builtin,
                    'locked' => $r->builtin && $r->base === 'super_admin',
                    'permissions' => (object) json_decode((string) $r->permissions, true),
                    'reach' => Permissions::reach($r->base),
                    'members' => $members->map(function ($u) { return ['id' => $u->id, 'name' => $u->name, 'username' => $u->username]; })->values(),
                ];
            })->values(),
            // Staff who can be moved into a school role (not super admins, not yourself).
            'staff' => $users->whereIn('user_type', self::bases())->where('id', '!=', Auth::id())
                ->map(function ($u) { return ['value' => (string) $u->id, 'label' => $u->name, 'base' => $u->user_type]; })->values(),
            'bases' => collect(self::bases())->map(function ($b) { return ['value' => $b, 'label' => Permissions::NAMES[$b]]; })->values(),
            'urls' => ['store' => route('roles.store'), 'update' => route('roles.update', ':id'), 'destroy' => route('roles.destroy', ':id'),
                'add' => route('roles.members.add', ':id'), 'remove' => route('roles.members.remove', ':id')],
        ]);
    }

    public function store(Request $req)
    {
        $d = $req->validate(['name' => 'required|string|max:60|unique:roles,name', 'base' => 'required|in:'.implode(',', self::bases())], [], ['base' => 'based on']);
        // Starts as the role it is based on.
        $from = DB::table('roles')->where(['base' => $d['base'], 'builtin' => 1])->value('permissions') ?: '{}';
        $id = DB::table('roles')->insertGetId(['name' => trim($d['name']), 'base' => $d['base'], 'builtin' => 0, 'permissions' => $from, 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['ok' => true, 'msg' => 'Role created.', 'id' => $id]);
    }

    public function update(Request $req, $id)
    {
        $role = DB::table('roles')->where('id', $id)->first();
        abort_unless($role, 404);
        if ($role->builtin && $role->base === 'super_admin') return Qs::json('The super admin role cannot be changed.', false);
        // Only the super admin may limit the admin role (admins cannot lock themselves out).
        if ($role->base === 'admin' && !Qs::userIsSuperAdmin()) return Qs::json('Only the super admin can change admin roles.', false);

        if ($role->builtin) $req->merge(['name' => $role->name]);
        $req->validate(['name' => 'required|string|max:60|unique:roles,name,'.$role->id]);
        $given = $req->input('permissions', []);
        if (is_string($given)) $given = json_decode($given, true);
        $reach = Permissions::reach($role->base);
        $set = [];
        foreach ((array) $given as $k => $v) {
            if (in_array($k, $reach, true) && in_array($v, ['view', 'off'], true)) $set[$k] = $v;
        }
        // Whoever edits roles keeps Roles and permissions.
        if ($this->isOwnRole($role)) unset($set['roles']);

        DB::table('roles')->where('id', $role->id)->update([
            'name' => $role->builtin ? $role->name : trim($req->name), 'permissions' => json_encode((object) $set), 'updated_at' => now(),
        ]);
        Permissions::forget();

        return Qs::jsonUpdateOk();
    }

    public function destroy($id)
    {
        $role = DB::table('roles')->where(['id' => $id, 'builtin' => 0])->first();
        abort_unless($role, 404);
        if (User::where('role_id', $role->id)->exists()) return Qs::json('Move its members to another role first.', false);
        DB::table('roles')->where('id', $role->id)->delete();

        return Qs::json('Role deleted.', true);
    }

    /** Put staff in a role: a school role sets their user type to its base; a built-in role takes them out of school roles. */
    public function addMembers(Request $req, $id)
    {
        $role = DB::table('roles')->where('id', $id)->first();
        abort_unless($role && in_array($role->base, self::bases(), true), 404);
        $ids = collect(is_array($req->input('users')) ? $req->input('users') : explode(',', (string) $req->input('users')))->map(function ($v) { return (int) $v; })->filter()->reject(function ($v) { return $v === (int) Auth::id(); });
        $users = User::whereIn('id', $ids)->whereIn('user_type', self::bases())->get();

        DB::transaction(function () use ($users, $role) {
            foreach ($users as $u) {
                DB::table('users')->where('id', $u->id)->update(['user_type' => $role->base, 'role_id' => $role->builtin ? null : $role->id]);
            }
        });
        Permissions::forget();

        return Qs::json($users->count() === 1 ? '1 person added.' : $users->count().' people added.', true);
    }

    /** Take someone out of a school role: back to the built-in role of their user type. */
    public function removeMember(Request $req, $id)
    {
        if (DB::table('roles')->where('id', $id)->value('base') === 'admin' && !Qs::userIsSuperAdmin()) return Qs::json('Only the super admin can change admin roles.', false);
        DB::table('users')->where(['id' => (int) $req->input('user'), 'role_id' => $id])->update(['role_id' => null]);
        Permissions::forget();

        return Qs::json('Removed from the role.', true);
    }

    /** Admins cannot make or fill admin roles (only the super admin gives admin rights). */
    protected static function bases(): array
    {
        return Qs::userIsSuperAdmin() ? self::BASES : array_values(array_diff(self::BASES, ['admin']));
    }

    protected function custom($roleId): bool
    {
        static $custom;
        $custom = $custom ?? DB::table('roles')->where('builtin', 0)->pluck('id')->all();

        return $roleId && in_array((int) $roleId, array_map('intval', $custom), true);
    }

    protected function isOwnRole($role): bool
    {
        $u = Auth::user();

        return (int) $u->role_id === (int) $role->id || (!$u->role_id && $role->builtin && $role->base === $u->user_type);
    }
}
