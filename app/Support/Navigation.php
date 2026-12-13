<?php

namespace App\Support;

use App\Helpers\Qs;
use App\Helpers\Ui;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/**
 * Sidebar navigation for the React shell.
 *
 * Visibility rules mirror resources/views/partials/menu.blade.php exactly.
 * They are a convenience only: every route keeps its own middleware checks.
 */
class Navigation
{
    public static function build(): array
    {
        if (! Auth::check()) {
            return [];
        }

        $sections = [];

        // The LEF Control Centre has its own menu.
        if (config('app.role') === 'control') {
            return [self::section('Control Centre', [
                self::item('Schools', 'school', 'control.index', ['control.index', 'control.show']),
                self::item('New school', 'plus', 'control.create'),
            ])];
        }

        $sections[] = self::section(null, [
            self::item('Dashboard', 'dashboard', 'dashboard', ['dashboard', 'home']),
        ]);

        /* Academics */
        $academics = [];

        if (Qs::userIsTeamSAT() || \App\Support\School::accountantSeesStudents()) {
            $students = [self::item('All students', 'users', 'students.index', ['students.index', 'students.list', 'students.show', 'students.edit'])];
            if (Qs::userIsTeamSA()) {
                $students[] = self::item('Admit student', null, 'students.create');
                if (!\App\Support\School::has('promotions_academic_admin_only') || Qs::userIsAcademicAdmin() || Qs::userIsSuperAdmin()) {
                    $students[] = self::item('Promote students', null, 'students.promotion');
                    $students[] = self::item('Manage promotions', null, 'students.promotion_manage');
                }
                $students[] = self::item('Graduated', null, 'students.graduated');
            }
            $academics[] = self::group('Students', 'graduation-cap', $students);
        }

        if (Qs::userIsTeamSAT()) {
            $exams = [];
            if (Qs::userIsAcademicLead()) {
                $exams[] = self::item('Exam list', null, 'exams.index', ['exams.index', 'exams.edit']);
                $exams[] = self::item('Grades', null, 'grades.index', ['grades.index', 'grades.edit']);
                $exams[] = self::item('Tabulation sheet', null, 'marks.tabulation');
            } elseif ((\App\Support\ReportTemplate::detailedOn() || \App\Support\MarkApprovals::on()) && \App\Support\TeacherScope::viewSectionIds()) {
                // Class teachers write report remarks from here (HODs read their department's).
                $exams[] = self::item('Tabulation sheet', null, 'marks.tabulation');
            }
            // Not for a teacher whose classes all have a benchmarks report (creche, nursery: no marks).
            if (!\App\Support\TeacherScope::applies() || array_diff(\App\Support\TeacherScope::markClassIds(), \App\Support\ReportTemplate::benchmarkClassIds())) {
                $exams[] = self::item('Marks entry', null, 'marks.index', ['marks.index', 'marks.manage']);
            }
            // Class teachers submit their class; heads of department (and the academic admin / admins) approve it.
            if (\App\Support\MarkApprovals::on() && (Qs::userIsAcademicLead() || \App\Support\MarkApprovals::isHod()
                || array_diff(\App\Models\Section::whereIn('id', \App\Support\TeacherScope::ownSectionIds())->pluck('my_class_id')->all(), \App\Support\ReportTemplate::benchmarkClassIds()))) {
                $exams[] = self::item('Marks approval', null, 'marks.approvals');
            }
            $exams[] = self::item('Results by class', null, 'marks.bulk', ['marks.bulk', 'marks.show']);
            // Admins, the academic admin, HODs and (unless report_design_leads_only) class teachers for their own class type.
            if (Qs::userIsAcademicLead() || (!\App\Support\School::has('report_design_leads_only') && \App\Support\TeacherScope::ownSectionIds())) {
                $exams[] = self::item('Report cards', null, 'reports.design');
            }
            $academics[] = self::group('Examinations', 'notebook-pen', $exams);
        }

        if (Qs::userIsTeamSAT()) {
            // The register, and the report of who was absent or late (admins and the academic admin: every class).
            $academics[] = self::group('Attendance', 'clipboard-check', [
                self::item('Register', null, 'attendance.index'),
                Qs::userIsAcademicLead() || \App\Support\TeacherScope::isDepartmentHead() ? self::item('Attendance report', null, 'attendance.report') : null,
            ]);
        }

        if (Qs::userIsAcademic() && !\App\Http\Controllers\SupportTeam\TimeTableController::hiddenFromUser()) {
            $academics[] = self::item('Timetables', 'calendar-clock', 'tt.index', ['tt.index', 'ttr.edit', 'ttr.show', 'ttr.manage']);
        }

        if (Qs::userIsStudent()) {
            $academics[] = self::item('My marksheet', 'scroll-text', ['marks.year_selector', Qs::hash(Auth::id())], ['marks.show', 'marks.year_selector']);
        }

        if (Qs::userIsParent()) {
            $academics[] = self::item('My children', 'users', 'my_children');
            $academics[] = self::item('Statement', 'receipt', 'my_children.statement');
            // Only their children's classes are listed (TimeTableController::visibleClassIds).
            if (!\App\Http\Controllers\SupportTeam\TimeTableController::hiddenFromUser()) {
                $academics[] = self::item('Timetables', 'calendar-clock', 'tt.index', ['tt.index', 'ttr.show']);
            }
        }

        if (Qs::userIsTeamSA()) {
            $academics[] = self::group('ClearEnroll', 'shield-check', [
                self::item('Verify student', null, 'clearenroll.student'),
                self::item('Verify teacher', null, 'clearenroll.teacher'),
                self::item('Fee status sync', null, 'clearenroll.sync'),
            ]);
        }
        if ($academics) {
            $sections[] = self::section('Academics', $academics);
        }

        /* Messages: parents, staff, a class (teachers: class teachers only, for their class's parents) */
        if (Qs::userIsTeamSA() || (Qs::userIsTeacher() && \App\Support\TeacherScope::ownSectionIds())) {
            // Admins approve everything; the academic admin approves teachers' messages.
            $waiting = Qs::userIsTeamAdmin() ? \App\Models\Message::where('status', 'pending')->count()
                : (Qs::userIsAcademicAdmin() ? \App\Models\Message::where('status', 'pending')->whereIn('sent_by', \App\User::where('user_type', 'teacher')->pluck('id'))->count() : 0);
            $sections[] = self::section('Communication', array_values(array_filter([
                self::item($waiting ? "Messages ({$waiting} to approve)" : 'Messages', 'megaphone', 'messages.index'),
                Qs::userIsTeamSA() ? self::item('Delivery report', 'send', 'messages.delivery') : null,
            ])));
        }

        /* Finance */
        if (Qs::userIsTeamAccount()) {
            // Feeding / Bus / Extra-curricular share one route, so "active" depends on the group.
            $service = function ($label, $group) {
                $item = self::item($label, null, ['finance.services', $group]);
                $item['active'] = Route::currentRouteName() === 'finance.services' && request()->route('group') === $group;
                return $item;
            };
            $sections[] = self::section('Finance', array_values(array_filter([
                self::item('Finance dashboard', 'chart', 'finance.dashboard'),
                self::item('Student payments', 'wallet', 'payments.manage', ['payments.manage', 'payments.invoice', 'payments.receipts']),
                self::item('Fee setup', 'banknote', 'payments.index', ['payments.index', 'payments.edit', 'payments.show', 'payments.create']),
                self::item('Income & expenses', 'receipt', 'finance.transactions', ['finance.transactions', 'finance.transactions.edit']),
                self::group('Reports', 'scroll-text', [
                    self::item('Ledger', null, 'finance.ledger'),
                    self::item('Fee breakdown', null, 'finance.fee_breakdown'),
                    Qs::userIsSuperAdmin() ? self::item('Trial balance', null, 'finance.trial_balance') : null,
                    self::item('Audit trail', null, 'finance.audit'),
                ]),
                self::item('Sales & inventory', 'shopping-bag', 'finance.sales'),
                self::group('Services', 'utensils', [
                    self::item('Assign services', null, 'finance.assign'),
                    self::item('Direct bills', null, 'finance.direct_bills'),
                    $service('Feeding', 'feeding'),
                    $service('Bus', 'bus'),
                    $service('Extra-curricular', 'extracurricular'),
                ]),
                self::item('Finance configuration', 'sliders', 'finance.config'),
            ])));
        }

        /* Administration */
        if (Qs::userIsTeamSA()) {
            $admin = array_filter([
                self::item('Analytics', 'chart', 'analytics'),
                self::item('School calendar', 'calendar', 'calendar.index'),
                self::group('Staff & users', 'user-cog', [
                    // Teaching and non-teaching staff (admins: every staff role; the academic admin: teachers and non-teaching staff).
                    self::item('Staff', null, 'staff.index', Qs::userIsTeamAdmin() ? ['staff.index'] : ['staff.index', 'users.index', 'users.show', 'users.edit']),
                    self::item('Staff attendance', null, 'staff.attendance'),
                    Qs::userIsTeamAdmin() ? self::item('Users', null, 'users.index', ['users.index', 'users.show', 'users.edit']) : null,
                ]),
                self::group('Classes & subjects', 'school', [
                    self::item('Classes', null, 'classes.index', ['classes.index', 'classes.edit']),
                    self::item('Class types', null, 'class_types.index'),
                    self::item('Grade remarks', null, 'grade_remarks.index'),
                    self::item('Sections', null, 'sections.index', ['sections.index', 'sections.edit']),
                    self::item('Subjects', null, 'subjects.index', ['subjects.index', 'subjects.edit']),
                    \App\Support\MarkApprovals::on() ? self::item('Departments', null, 'departments.index') : null,
                ]),
                // Only for schools with boarding (Settings → Boarding facility).
                Qs::getSetting('has_boarding') ? self::item('Dormitories', 'bed-double', 'dorms.index', ['dorms.index', 'dorms.edit']) : null,
                Qs::userIsTeamAdmin() ? self::group('System', 'settings', [
                    Qs::userIsSuperAdmin() ? self::item('Settings', null, 'settings') : null,
                    self::item('Dropdown lists', null, 'lists.index'),
                    self::item('Roles and permissions', null, 'roles.index'),
                    Qs::userIsSuperAdmin() ? self::item('Activity log', null, 'activity_log') : null,
                ]) : null,
            ]);

            $sections[] = self::section('Administration', array_values($admin));
        } elseif (Qs::userManagesClasses()) {
            $sections[] = self::section('Administration', [self::group('Classes & subjects', 'school', [
                self::item('Classes', null, 'classes.index', ['classes.index', 'classes.edit']),
                self::item('Sections', null, 'sections.index', ['sections.index', 'sections.edit']),
                self::item('Subjects', null, 'subjects.index', ['subjects.index', 'subjects.edit']),
            ])]);
        }

        return array_values(array_filter($sections, function ($s) {
            return count($s['items']) > 0;
        }));
    }

    protected static function section(?string $label, array $items): array
    {
        return ['label' => $label, 'items' => array_values(array_filter($items))];
    }

    protected static function group(string $label, string $icon, array $children): ?array
    {
        $children = array_values(array_filter($children));
        if (!$children) return null;   // every page in it turned off for this role
        $active = collect($children)->contains('active', true);

        return ['label' => $label, 'icon' => $icon, 'children' => $children, 'active' => $active];
    }

    /**
     * @param  string|array  $route  route name, or [name, ...params]
     */
    protected static function item(string $label, ?string $icon, $route, array $activeRoutes = []): ?array
    {
        $name = is_array($route) ? $route[0] : $route;
        if (!Permissions::shows($name)) return null;   // turned off in Roles and permissions
        $params = is_array($route) ? array_slice($route, 1) : [];
        $current = Route::currentRouteName();

        return [
            'label' => $label,
            'icon' => $icon,
            'href' => route($name, $params),
            // Converted pages are visited through Inertia, the rest with a normal page load.
            'spa' => Ui::isConverted($name),
            'active' => in_array($current, $activeRoutes ?: [$name], true),
        ];
    }
}
