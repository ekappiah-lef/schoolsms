<?php

namespace App\Support;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Roles and permissions. Every page and action belongs to one permission, grouped like the menu.
 *
 * Built-in roles (one per user type: academic admin, teacher …) keep their own rules and can only be narrowed:
 * their permissions list what is turned off. A school-made role (e.g. Stores) runs at admin level underneath and
 * has exactly what is ticked: its permissions list what is on, anything else is off (super admin pages never).
 */
class Permissions
{
    /** area => [label, [permission => [label, [route names]]]] */
    const AREAS = [
        'students' => ['Students', [
            'students.list' => ['All students and profiles', ['students.index', 'students.show', 'students.search', 'students.list']],
            'students.admit' => ['Admit student', ['students.create', 'students.store']],
            'students.edit' => ['Edit students, status and passwords', ['students.edit', 'students.update', 'st.reset_pass', 'students.notify', 'students.deactivate', 'students.reactivate', 'students.leave', 'students.readmit', 'students.destroy']],
            'students.promote' => ['Promote students', ['students.promotion', 'students.promotion_manage', 'students.promote', 'students.promote_selector', 'students.promotion_reset', 'students.promotion_reset_all']],
            'students.graduated' => ['Graduated', ['students.graduated', 'st.not_graduated']],
        ]],
        'exams' => ['Examinations', [
            'exams.list' => ['Exam list', ['exams.index', 'exams.create', 'exams.store', 'exams.show', 'exams.edit', 'exams.update', 'exams.destroy']],
            'exams.grades' => ['Grades and grade remarks', ['grades.index', 'grades.create', 'grades.store', 'grades.show', 'grades.edit', 'grades.update', 'grades.destroy', 'grade_remarks.index', 'grade_remarks.store', 'grade_remarks.update', 'grade_remarks.destroy']],
            'exams.tabulation' => ['Tabulation sheet and report remarks', ['marks.tabulation', 'marks.tabulation_select', 'marks.print_tabulation', 'marks.remarks.form', 'marks.remarks.save', 'marks.email_class_reports']],
            'exams.marks' => ['Marks entry', ['marks.index', 'marks.selector', 'marks.manage', 'marks.update', 'marks.history', 'marks.register']],
            'exams.approval' => ['Marks approval', ['marks.approvals', 'marks.approval']],
            'exams.results' => ['Results by class and report cards', ['marks.bulk', 'marks.bulk_select', 'marks.show', 'marks.print', 'marks.year_selector', 'marks.year_select', 'marks.comment_update', 'marks.skills_update', 'marks.email_report', 'marks.sms_report']],
            'exams.design' => ['Report card design', ['reports.design', 'reports.design.preview', 'reports.design.save']],
            'exams.pins' => ['Result pins', ['pins.index', 'pins.create', 'pins.store', 'pins.destroy']],
        ]],
        'attendance' => ['Attendance', [
            'attendance.register' => ['Register', ['attendance.index', 'attendance.store', 'attendance.alert']],
            'attendance.report' => ['Attendance report', ['attendance.report', 'attendance.report.pdf', 'attendance.report.send', 'attendance.report.send_all']],
        ]],
        'timetables' => ['Timetables', [
            'timetables' => ['Timetables', ['tt.index', 'tt.store', 'tt.update', 'tt.delete', 'ttr.show', 'ttr.print', 'ttr.manage', 'ttr.store', 'ttr.edit', 'ttr.update', 'ttr.destroy', 'ts.store', 'ts.use', 'ts.edit', 'ts.update', 'ts.destroy']],
        ]],
        'clearenroll' => ['ClearEnroll', [
            'clearenroll' => ['ClearEnroll', ['clearenroll.student', 'clearenroll.teacher', 'clearenroll.search', 'clearenroll.sync', 'clearenroll.sync.run']],
        ]],
        'messages' => ['Messages', [
            'messages' => ['Messages', ['messages.index', 'messages.count', 'messages.store', 'messages.approve', 'messages.reject']],
            'messages.delivery' => ['Delivery report', ['messages.delivery']],
        ]],
        'finance' => ['Finance', [
            'finance.dashboard' => ['Finance dashboard', ['finance.dashboard', 'finance.fee_students', 'finance.payment_mode']],
            'finance.payments' => ['Student payments and receipts', ['payments.manage', 'payments.select_class', 'payments.invoice', 'payments.receipts', 'payments.pdf_receipts', 'payments.pay_now', 'payments.reset_record', 'payments.cancel_bill', 'payments.write_off', 'payments.send_invoice', 'payments.send_report', 'payments.send_class_invoices', 'payments.send_all_bills', 'payments.fee_reminders', 'payments.momo', 'payments.paystack', 'paystack.otp', 'receipts.show', 'receipts.pdf', 'receipts.send', 'optional_fees.pay', 'optional_fees.reset']],
            'finance.fees' => ['Fee setup', ['payments.index', 'payments.select_year', 'payments.create', 'payments.store', 'payments.show', 'payments.edit', 'payments.update', 'payments.destroy', 'payments.copy_term', 'payments.next_bills']],
            'finance.transactions' => ['Income and expenses', ['finance.transactions', 'finance.transactions.store', 'finance.transactions.edit', 'finance.transactions.update', 'finance.transactions.destroy', 'finance.transactions.voucher', 'finance.transactions.voucher_pdf']],
            'finance.reports' => ['Ledger, fee breakdown, trial balance and audit trail', ['finance.ledger', 'finance.fee_breakdown', 'finance.trial_balance', 'finance.audit', 'finance.audit.restore', 'finance.audit.decide']],
            'finance.sales' => ['Sales and inventory (stores)', ['finance.sales', 'finance.sales.items.store', 'finance.sales.items.update', 'finance.sales.items.restock', 'finance.sales.sell', 'finance.sales.return']],
            'finance.services' => ['Services and direct bills', ['finance.assign', 'finance.assign.save', 'finance.assign.direct', 'finance.assign.school_fee', 'finance.assign.direct.remove', 'finance.direct_bills', 'finance.services', 'finance.services.add']],
            'finance.config' => ['Finance configuration', ['finance.config', 'finance.discounts.store', 'finance.discounts.update', 'finance.discounts.destroy', 'finance.early_payment', 'finance.options.store', 'finance.options.update', 'finance.options.destroy', 'finance.routes.store', 'finance.routes.update', 'finance.routes.destroy', 'finance.notices', 'finance.term_days']],
        ]],
        'school' => ['School', [
            'analytics' => ['Analytics', ['analytics']],
            'calendar' => ['School calendar', ['calendar.index', 'calendar.save']],
        ]],
        'staff' => ['Staff and users', [
            'staff.list' => ['Staff', ['staff.index']],
            'staff.attendance' => ['Staff attendance', ['staff.attendance', 'staff.attendance.save']],
            'users' => ['Users and passwords', ['users.index', 'users.create', 'users.store', 'users.show', 'users.edit', 'users.update', 'users.destroy', 'users.reset_pass', 'users.signature', 'users.signature.remove']],
        ]],
        'classes' => ['Classes and subjects', [
            'classes' => ['Classes, sections and subjects', ['classes.index', 'classes.create', 'classes.store', 'classes.show', 'classes.edit', 'classes.update', 'classes.destroy', 'sections.index', 'sections.create', 'sections.store', 'sections.show', 'sections.edit', 'sections.update', 'sections.destroy', 'subjects.index', 'subjects.create', 'subjects.store', 'subjects.show', 'subjects.edit', 'subjects.update', 'subjects.destroy']],
            'classes.setup' => ['Class types, departments and dormitories', ['class_types.index', 'class_types.store', 'class_types.update', 'class_types.destroy', 'departments.index', 'departments.store', 'departments.update', 'departments.destroy', 'dorms.index', 'dorms.create', 'dorms.store', 'dorms.show', 'dorms.edit', 'dorms.update', 'dorms.destroy']],
        ]],
        'system' => ['System', [
            'settings' => ['Settings', ['settings', 'settings.update']],
            'activity_log' => ['Activity log', ['activity_log']],
            'lists' => ['Dropdown lists', ['lists.index', 'lists.save', 'lists.design']],
            'roles' => ['Roles and permissions', ['roles.index', 'roles.store', 'roles.update', 'roles.destroy', 'roles.members.add', 'roles.members.remove']],
        ]],
    ];

    /** Pages everyone signed in keeps (or that are not for staff at all): no permission. */
    const ALWAYS = ['dashboard', 'home', 'login', 'logout', 'register', 'password.request', 'password.reset', 'password.email', 'password.update', 'my_account', 'my_account.update',
        'my_account.change_pass', 'get_class_sections', 'get_class_subjects', 'get_lga', 'ui.mode', 'session.ping', 'healthz', 'privacy_policy', 'terms_of_use', 'teachers.index',
        'my_children', 'my_children.statement', 'my_children.statement_pdf', 'fees.statement', 'reports.link', 'momo.pay', 'momo.status', 'momo.callback', 'paystack.pay', 'paystack.callback',
        'paystack.status', 'paystack.webhook', 'pins.enter', 'pins.verify'];

    /** Sent with POST but only read (open a sheet, preview): allowed with view only. */
    const READS = ['marks.selector', 'marks.bulk_select', 'marks.tabulation_select', 'marks.year_select', 'payments.select_class', 'payments.select_year', 'reports.design.preview',
        'clearenroll.search', 'students.promote_selector', 'messages.count'];

    /** What each built-in role can reach today (the ticks offered for it, and for roles based on it). */
    const REACH = [
        'super_admin' => '*',
        'admin' => '*',
        'academic_admin' => ['students.*', 'exams.*', 'attendance.*', 'timetables', 'clearenroll', 'messages', 'messages.delivery', 'analytics', 'calendar', 'staff.list', 'staff.attendance', 'classes', 'classes.setup'],
        'academic_head' => ['students.list', 'exams.*', 'attendance.*', 'timetables', 'classes'],
        'teacher' => ['students.list', 'exams.marks', 'exams.results', 'exams.tabulation', 'exams.approval', 'exams.design', 'attendance.register', 'attendance.report', 'timetables', 'messages', 'classes'],
        'accountant' => ['students.list', 'finance.*'],
        'librarian' => [],
        'non_teaching' => [],
        'parent' => ['exams.results', 'timetables'],
        'student' => ['exams.results', 'timetables'],
    ];

    /** Not offered to school-made roles (super admin pages, and managing roles). */
    const SYSTEM = ['settings', 'activity_log', 'roles', 'lists'];

    const NAMES = ['super_admin' => 'Super admin', 'admin' => 'Admin', 'academic_admin' => 'Academic admin', 'academic_head' => 'HOD', 'teacher' => 'Teacher',
        'accountant' => 'Accountant', 'librarian' => 'Librarian', 'non_teaching' => 'Non-teaching staff', 'parent' => 'Parent', 'student' => 'Student'];

    private static $byRoute;
    private static $roles = [];

    /** What a school-made role can be given. */
    public static function tickable(): array
    {
        return array_values(array_diff(self::all(), self::SYSTEM));
    }

    public static function all(): array
    {
        return collect(self::AREAS)->flatMap(function ($a) { return array_keys($a[1]); })->all();
    }

    /** The permission a route belongs to (null: always allowed, or not a school page). */
    public static function keyFor(?string $route): ?string
    {
        if (self::$byRoute === null) {
            self::$byRoute = [];
            foreach (self::AREAS as $a) foreach ($a[1] as $key => $p) foreach ($p[1] as $r) self::$byRoute[$r] = $key;
        }

        return $route ? (self::$byRoute[$route] ?? null) : null;
    }

    /** Permissions a built-in role can reach. */
    public static function reach(string $base): array
    {
        $r = self::REACH[$base] ?? [];
        if ($r === '*') return self::all();

        return array_values(array_filter(self::all(), function ($k) use ($r) {
            foreach ($r as $p) if ($p === $k || (substr($p, -2) === '.*' && strpos($k, substr($p, 0, -1)) === 0)) return true;
            return false;
        }));
    }

    public static function ready(): bool
    {
        static $ready = false;
        return $ready ?: ($ready = Schema::hasTable('roles'));
    }

    /** The role of a user: their own (school-made) role, else the built-in role of their user type. */
    public static function roleOf($user)
    {
        if (!$user || !self::ready()) return null;
        $k = (int) ($user->role_id ?? 0).':'.$user->user_type;
        if (!array_key_exists($k, self::$roles)) {
            $role = !empty($user->role_id) ? DB::table('roles')->where('id', $user->role_id)->first() : null;
            self::$roles[$k] = $role ?: DB::table('roles')->where(['base' => $user->user_type, 'builtin' => 1])->first();
        }

        return self::$roles[$k];
    }

    public static function forget(): void
    {
        self::$roles = [];
    }

    /** full, view or off. */
    public static function level(string $key, $user = null): string
    {
        $user = $user ?: Auth::user();
        $role = self::roleOf($user);
        if (!$role || $role->builtin && $role->base === 'super_admin') return 'full';
        $set = (array) json_decode((string) $role->permissions, true);
        if (!$role->builtin) {   // only what is ticked
            $v = in_array($key, self::SYSTEM, true) ? 'off' : ($set[$key] ?? 'off');
            return in_array($v, ['full', 'view'], true) ? $v : 'off';
        }

        return in_array($set[$key] ?? 'full', ['view', 'off'], true) ? $set[$key] : 'full';
    }

    /** Not turned off for the signed-in user. */
    public static function can(string $key): bool
    {
        return !Auth::check() || self::level($key) !== 'off';
    }

    /** May the signed-in user use this route (with this HTTP method)? */
    public static function allows(?string $route, string $method = 'GET', $user = null): bool
    {
        $key = self::keyFor($route);
        if ($key === null) return true;
        $level = self::level($key, $user);
        if ($level === 'off') return false;

        return $level === 'full' || in_array(strtoupper($method), ['GET', 'HEAD'], true) || in_array($route, self::READS, true);
    }

    /** Shown in the menu: not turned off. */
    public static function shows(?string $route): bool
    {
        $key = self::keyFor($route);

        return $key === null || !Auth::check() || self::level($key) !== 'off';
    }

    /** The built-in roles, one per user type, created once (nothing turned off). */
    public static function seed(): void
    {
        if (!self::ready()) return;
        foreach (self::NAMES as $base => $name) {
            if (!DB::table('roles')->where(['base' => $base, 'builtin' => 1])->exists()) {
                DB::table('roles')->insert(['name' => $name, 'base' => $base, 'builtin' => 1, 'permissions' => '{}', 'created_at' => now(), 'updated_at' => now()]);
            }
        }
    }
}
