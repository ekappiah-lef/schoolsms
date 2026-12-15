<?php

namespace App\Support;

use App\Helpers\Qs;
use App\Models\ClassMarkApproval;
use App\Models\Department;
use App\Models\Exam;
use App\Models\Mark;
use App\Models\MarkApproval;
use App\Models\StudentRecord;
use App\Models\Subject;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Heads of department check and approve marks (schools with the hod_marks_approval switch), a class section at a time.
 *
 *  - Subject teachers enter their own subjects. When everything is in, the class teacher submits the class:
 *    every subject of every student, once. Missing scores are listed first.
 *  - While submitted or approved, the marks are locked: nobody can change one.
 *  - The HOD of the class (or the academic admin or an admin) opens each student's results, then approves the class, or
 *    returns a student (or the whole class) saying what to correct. Only returned students are open again.
 *  - The class teacher can withdraw a class they submitted until it is approved.
 *  - Report cards are not sent to parents until the class is approved.
 *
 * Every step is kept in the history (who, when, note). Subjects approved one by one before this (mark_approvals)
 * stay locked until the class is submitted, except where a student still has a score missing; the HOD can reopen them.
 */
class MarkApprovals
{
    const SUBMITTED = 'submitted';
    const APPROVED = 'approved';
    const RETURNED = 'returned';

    public static function on(): bool
    {
        return School::has('hod_marks_approval');
    }

    public static function sheet($examId, $classId, $sectionId, $subjectId, $year): ?MarkApproval
    {
        return MarkApproval::where(['exam_id' => $examId, 'my_class_id' => $classId, 'section_id' => $sectionId, 'subject_id' => $subjectId, 'year' => $year])->first();
    }

    /** Departments the signed-in user heads. */
    public static function headedDepartmentIds(?int $userId = null): array
    {
        return Department::where('hod_id', $userId ?: Auth::id())->pluck('id')->map(function ($v) { return (int) $v; })->all();
    }

    /** Schools whose departments cover class types (Lower Grade, Upper Grade …) rather than subjects. */
    public static function byClassType(): bool
    {
        return School::has('departments_by_class_type');
    }

    /** Class types covered by the departments the user heads. */
    public static function headedClassTypeIds(?int $userId = null): array
    {
        return Department::where('hod_id', $userId ?: Auth::id())->get()->flatMap(function ($d) { return (array) $d->class_type_ids; })
            ->map(function ($v) { return (int) $v; })->unique()->values()->all();
    }

    /** The department a subject's marks go to: by its class type, or by the subject. */
    public static function departmentFor($subject): ?Department
    {
        if (!$subject) return null;
        if (self::byClassType()) {
            $type = (int) DB::table('my_classes')->where('id', $subject->my_class_id)->value('class_type_id');
            // The department made for that level comes before one that covers several levels (e.g. head of all departments).
            return Department::with('hod')->get()->filter(function ($d) use ($type) { return in_array($type, array_map('intval', (array) $d->class_type_ids), true); })
                ->sortBy(function ($d) { return [count((array) $d->class_type_ids), $d->id]; })->first();
        }
        return $subject->department_id ? Department::with('hod')->find($subject->department_id) : null;
    }

    public static function isHod(?int $userId = null): bool
    {
        return self::on() && count(self::byClassType() ? self::headedClassTypeIds($userId) : self::headedDepartmentIds($userId)) > 0;
    }

    /**
     * May the signed-in user approve or return this subject's marks (of one class section)? HOD of its department,
     * the academic admin or an admin. Nobody approves marks they entered as the teacher of that section.
     */
    public static function canReview($subjectId, $sectionId = null): bool
    {
        if (!self::on()) return false;
        $subject = Subject::find($subjectId, ['id', 'department_id', 'teacher_id', 'my_class_id']);
        $teachesIt = $subject && !School::has('heads_approve_own_marks') && self::teaches($subject, $sectionId);
        if (Qs::userIsTeamSA()) return true;
        if (Qs::userIsAcademicLead()) return !$teachesIt;   // an HOD's own marks go to the academic admin
        $dept = self::departmentFor($subject);

        // An HOD does not approve their own marks: those go to the academic admin.
        return $subject && $dept && (int) $dept->hod_id === (int) Auth::id() && !$teachesIt;
    }

    /** Does the signed-in user teach this subject: in that section when it has teachers per section, otherwise at all? */
    protected static function teaches($subject, $sectionId): bool
    {
        $me = (int) Auth::id();
        $bySection = SubjectTeachers::bySection((int) $subject->id);
        if ($sectionId !== null && $bySection) {
            return in_array($me, $bySection[(int) $sectionId] ?? [], true);
        }
        return (int) $subject->teacher_id === $me || in_array((int) $subject->id, SubjectTeachers::subjectIdsOf($me), true);
    }

    /** The class section's submission for an exam, if any. */
    public static function classSheet($examId, $classId, $sectionId, $year): ?ClassMarkApproval
    {
        return ClassMarkApproval::where(['exam_id' => $examId, 'my_class_id' => $classId, 'section_id' => $sectionId, 'year' => $year])->first();
    }

    /** May the signed-in user submit or withdraw this section's marks? Its class teachers; an admin or the academic admin for them. */
    public static function canSubmitClass($sectionId): bool
    {
        return self::on() && (Qs::userIsTeamSA() || in_array((int) $sectionId, TeacherScope::ownSectionIds(), true));
    }

    /**
     * May the signed-in user approve or return this section's marks? The HOD of its class type, the academic admin or
     * an admin. Unless heads_approve_own_marks, not an HOD who is the class teacher or teaches a subject there.
     */
    public static function canReviewClass($classId, $sectionId): bool
    {
        if (!self::on()) return false;
        if (Qs::userIsTeamSA()) return true;
        $type = (int) DB::table('my_classes')->where('id', $classId)->value('class_type_id');
        if (!Qs::userIsAcademicLead() && !(self::byClassType() && in_array($type, self::headedClassTypeIds(), true))) return false;

        return School::has('heads_approve_own_marks')
            || (!in_array((int) $sectionId, TeacherScope::ownSectionIds(), true) && empty(TeacherScope::markAccess((int) $classId)[(int) $sectionId]));
    }

    /** Which marks of a subject sheet cannot be changed now: a function taking a mark, true when it is locked. */
    public static function lock($examId, $classId, $sectionId, $subjectId, $year): \Closure
    {
        if (!self::on()) return function () { return false; };
        if ($c = self::classSheet($examId, $classId, $sectionId, $year)) {
            $open = $c->status === self::RETURNED ? (array) $c->returned : [];
            return function ($mark) use ($open) { return !isset($open[0]) && !isset($open[$mark->student_id]); };
        }
        $s = self::sheet($examId, $classId, $sectionId, $subjectId, $year);
        $approved = $s && $s->status === self::APPROVED;

        return function ($mark) use ($approved) { return $approved && self::complete($mark); };
    }

    /** Every score box of the mark is filled. */
    protected static function complete($mark): bool
    {
        return !in_array(null, Assessment::scores($mark), true);
    }

    /** What the marks page shows for one subject: where the class stands, and what was returned. */
    public static function forPage($examId, $classId, $sectionId, $subjectId, $year): ?array
    {
        if (!self::on()) return null;
        $c = self::classSheet($examId, $classId, $sectionId, $year);
        $s = self::sheet($examId, $classId, $sectionId, $subjectId, $year);
        $approved = $s && $s->status === self::APPROVED;

        return [
            'status' => $c->status ?? ($approved ? 'subject_approved' : 'draft'),
            'hod' => self::reviewerName($classId),
            'note' => $c ? ((array) $c->returned)[0] ?? null : ($s && $s->status === self::RETURNED ? $s->note : null),
            'history' => array_reverse(array_merge((array) ($s->history ?? []), (array) ($c->history ?? []))),
            // A subject approved by itself earlier: the HOD can open it again before the class is submitted.
            'canReturn' => !$c && $approved && self::canReviewClass($classId, $sectionId),
        ];
    }

    /** Where a class section stands: status, what is missing, who was returned and the next steps for this user. */
    public static function forClass($examId, $classId, $sectionId, $year): ?array
    {
        if (!self::on() || in_array((int) $classId, ReportTemplate::benchmarkClassIds(), true)) return null;
        $c = self::classSheet($examId, $classId, $sectionId, $year);
        $status = $c->status ?? 'draft';
        $submit = self::canSubmitClass($sectionId);
        $review = self::canReviewClass($classId, $sectionId);
        $returned = $status === self::RETURNED ? (array) $c->returned : [];
        $names = DB::table('users')->whereIn('id', array_keys($returned))->pluck('name', 'id');

        return [
            'status' => $status,
            'hod' => self::reviewerName($classId),
            'note' => $returned[0] ?? null,
            'returned' => collect($returned)->except([0])->map(function ($note, $id) use ($names) {
                return ['id' => (int) $id, 'name' => $names[$id] ?? '', 'note' => $note];
            })->sortBy('name')->values()->all(),
            'missing' => self::missing($examId, $classId, $sectionId, $year),
            'history' => array_reverse((array) ($c->history ?? [])),
            'canSubmit' => $submit && in_array($status, ['draft', self::RETURNED], true),
            'canWithdraw' => $submit && $status === self::SUBMITTED,
            'canApprove' => $review && $status === self::SUBMITTED,
            'canReturn' => $review && $c !== null,
        ];
    }

    /** The HOD of a class, where departments cover class types. */
    protected static function reviewerName($classId): ?string
    {
        if (!self::byClassType()) return null;

        return optional(optional(self::departmentFor((object) ['my_class_id' => $classId]))->hod)->name;
    }

    /** Subjects on the report with a score missing for a student in school: subject, none (nothing entered), students. */
    public static function missing($examId, $classId, $sectionId, $year): array
    {
        $students = StudentRecord::inSchool()->where(['my_class_id' => $classId, 'section_id' => $sectionId])->with('user:id,name')->get()
            ->mapWithKeys(function ($r) { return [(int) $r->user_id => optional($r->user)->name]; })->sort();
        $marks = Mark::where(['exam_id' => $examId, 'my_class_id' => $classId, 'section_id' => $sectionId, 'year' => $year])->get()->groupBy('subject_id');
        $out = [];
        foreach (ReportSubjects::filter(Subject::where('my_class_id', $classId)->orderBy('name')->get(['id', 'name'])) as $sub) {
            $rows = ($marks[$sub->id] ?? collect())->keyBy('student_id');
            $left = $students->reject(function ($name, $id) use ($rows) { return isset($rows[$id]) && self::complete($rows[$id]); });
            if ($left->isEmpty()) continue;
            $any = $rows->contains(function ($m) { return (bool) array_filter(Assessment::scores($m), function ($v) { return $v !== null; }); });
            $out[] = ['subject' => $sub->name, 'none' => !$any, 'students' => $left->values()->all()];
        }

        return $out;
    }

    /** Submit, withdraw, approve or return a class section; returns an error message, or null when done. */
    public static function act(string $action, $examId, $classId, $sectionId, $year, ?string $note, int $studentId = 0): ?string
    {
        $page = self::forClass($examId, $classId, $sectionId, $year);
        $allowed = ['submit' => 'canSubmit', 'withdraw' => 'canWithdraw', 'approve' => 'canApprove', 'return' => 'canReturn'];
        if (!$page || !isset($allowed[$action]) || !$page[$allowed[$action]]) {
            return 'This step is not possible for this class now. Reload the page.';
        }
        $note = trim((string) $note) ?: null;
        $where = ['exam_id' => $examId, 'my_class_id' => $classId, 'section_id' => $sectionId, 'year' => $year];
        if ($action === 'return' && !$note) {
            return 'Say what needs to be corrected.';
        }
        if ($action === 'return' && $studentId && !Mark::where($where)->where('student_id', $studentId)->exists()) {
            return 'This student has no marks in this class.';
        }
        if ($action === 'submit') {
            $term = (int) Exam::where(['id' => $examId, 'year' => $year])->value('term');
            if (!$term || !Mark::where($where)->whereNotNull('tex'.$term)->exists()) {
                return 'Enter and save the marks before submitting them.';
            }
        }

        DB::transaction(function () use ($action, $where, $note, $studentId) {
            $c = ClassMarkApproval::where($where)->lockForUpdate()->first() ?: new ClassMarkApproval($where);
            $was = $c->status;
            $returned = $was === self::RETURNED ? (array) $c->returned : [];
            if ($action === 'return') $returned[$studentId] = $note;
            if ($action === 'withdraw') $returned = [0 => $note ?: 'Withdrawn by the class teacher for correction.'];
            $c->status = ['submit' => self::SUBMITTED, 'withdraw' => self::RETURNED, 'approve' => self::APPROVED, 'return' => self::RETURNED][$action];
            $c->returned = $c->status === self::RETURNED ? $returned : null;
            $by = ['submit' => 'submitted', 'approve' => 'reviewed', 'return' => 'reviewed'][$action] ?? null;
            if ($by) $c->fill([$by.'_by' => Auth::id(), $by.'_at' => now()]);
            $label = ['submit' => 'Submitted to HOD', 'withdraw' => 'Withdrawn for correction', 'approve' => 'Approved',
                'return' => $was === self::APPROVED ? 'Reopened for correction' : 'Returned for correction'][$action];
            if ($studentId && $action === 'return') $label .= ': '.DB::table('users')->where('id', $studentId)->value('name');
            $c->history = array_merge((array) ($c->history ?? []), [['action' => $label, 'by' => optional(Auth::user())->name, 'at' => now()->toDateTimeString(), 'note' => $note]]);
            $c->save();
        });

        return null;
    }

    /** Open a subject that was approved by itself (before classes were approved as a whole). */
    public static function reopenSubject($examId, $classId, $sectionId, $subjectId, $year, ?string $note): ?string
    {
        $page = self::forPage($examId, $classId, $sectionId, $subjectId, $year);
        if (!$page || !$page['canReturn']) return 'This step is not possible for these marks now. Reload the page.';
        if (!($note = trim((string) $note))) return 'Say what needs to be corrected.';
        $s = self::sheet($examId, $classId, $sectionId, $subjectId, $year);
        $s->fill(['status' => self::RETURNED, 'reviewed_by' => Auth::id(), 'reviewed_at' => now(), 'note' => $note]);
        $s->history = array_merge((array) ($s->history ?? []), [['action' => 'Reopened for correction', 'by' => optional(Auth::user())->name, 'at' => now()->toDateTimeString(), 'note' => $note]]);
        $s->save();

        return null;
    }

    /** Must this section's reports wait for the HOD? Never when the switch is off, or for a class without marks entry. */
    public static function unapproved($examId, $classId, $sectionId, $year): bool
    {
        if (!self::on() || in_array((int) $classId, ReportTemplate::benchmarkClassIds(), true)) return false;
        $c = self::classSheet($examId, $classId, $sectionId, $year);

        return !$c || $c->status !== self::APPROVED;
    }

    /** Sections whose subjects were all approved one by one, with nothing missing, count as approved. */
    public static function adoptSubjectApprovals(): int
    {
        if (!self::on()) return 0;
        $n = 0;
        $sections = MarkApproval::where('status', self::APPROVED)->get()->groupBy(function ($a) { return implode('|', [$a->exam_id, $a->my_class_id, $a->section_id, $a->year]); });
        foreach ($sections as $k => $done) {
            [$exam, $class, $section, $year] = explode('|', $k);
            $all = ReportSubjects::filter(Subject::where('my_class_id', $class)->get(['id', 'name']))->pluck('id');
            if ($all->isEmpty() || $all->diff($done->pluck('subject_id'))->isNotEmpty()) continue;
            if (self::missing($exam, $class, $section, $year) || self::classSheet($exam, $class, $section, $year)) continue;
            $last = $done->sortByDesc('reviewed_at')->first();
            ClassMarkApproval::create(['exam_id' => $exam, 'my_class_id' => $class, 'section_id' => $section, 'year' => $year, 'status' => self::APPROVED,
                'submitted_by' => $last->submitted_by, 'submitted_at' => $last->submitted_at, 'reviewed_by' => $last->reviewed_by, 'reviewed_at' => $last->reviewed_at,
                'history' => [['action' => 'Approved (every subject)', 'by' => DB::table('users')->where('id', $last->reviewed_by)->value('name'), 'at' => optional($last->reviewed_at)->toDateTimeString(), 'note' => null]]]);
            $n++;
        }

        return $n;
    }

    /** Every class section with marks entry that the signed-in user submits or reviews, for this year's exams. */
    public static function overview(string $year): array
    {
        $none = ReportTemplate::benchmarkClassIds();
        $mine = TeacherScope::viewSectionIds();
        $lead = Qs::userIsAcademicLead();
        $counts = StudentRecord::inSchool()->selectRaw('section_id, count(*) as n')->groupBy('section_id')->pluck('n', 'section_id');
        $order = ClassOrder::sort(\App\Models\MyClass::all())->pluck('id')->flip();
        $sections = \App\Models\Section::with('my_class')->get()->filter(function ($s) use ($none, $mine, $lead, $counts) {
            return $s->my_class && !in_array((int) $s->my_class_id, $none, true) && !empty($counts[$s->id]) && ($lead || in_array((int) $s->id, $mine, true));
        })->sortBy(function ($s) use ($order) { return sprintf('%05d', $order[$s->my_class_id] ?? 9999).$s->name; });
        $sheets = ClassMarkApproval::where('year', $year)->get()->keyBy(function ($c) { return $c->exam_id.'|'.$c->section_id; });
        $subjects = ReportSubjects::filter(Subject::get(['id', 'my_class_id']))->countBy('my_class_id');
        $rows = [];
        foreach (Exam::where('year', $year)->orderBy('term')->get() as $exam) {
            if (!Mark::where(['exam_id' => $exam->id, 'year' => $year])->whereNotNull('tex'.(int) $exam->term)->exists()) continue;
            foreach ($sections as $s) {
                $c = $sheets[$exam->id.'|'.$s->id] ?? null;
                $total = $subjects[$s->my_class_id] ?? 0;
                $rows[] = [
                    'id' => $exam->id.'-'.$s->id, 'class' => trim($s->my_class->name.' '.$s->name), 'exam' => $exam->name,
                    'teacher' => ClassTeachers::names((int) $s->id), 'students' => (int) $counts[$s->id],
                    'subjects' => $total, 'ready' => max(0, $total - count(self::missing($exam->id, $s->my_class_id, $s->id, $year))),
                    'status' => $c->status ?? 'draft',
                    'returned' => $c && $c->status === self::RETURNED ? count(array_diff(array_keys((array) $c->returned), [0])) : 0,
                    'at' => $c ? optional($c->updated_at)->toDateTimeString() : null,
                    'url' => route('marks.tabulation', [$exam->id, $s->my_class_id, $s->id]),
                ];
            }
        }

        return $rows;
    }
}
