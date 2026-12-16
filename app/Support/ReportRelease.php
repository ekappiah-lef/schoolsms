<?php

namespace App\Support;

use App\Http\Controllers\SupportTeam\MarkController;
use App\Models\ExamRecord;
use App\Models\NotificationLog;
use App\Models\StudentRecord;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A report card held back for fees goes to the parents by itself once the fees are paid in full: when that
 * exam's reports were released (vacation day for the whole school, or a class's reports sent), the class's
 * marks are approved and the parents have not had it yet. Nothing goes out before reports are released.
 */
class ReportRelease
{
    const KEY = 'reports_released';

    /** ['year', 'exam', 'all' => bool, 'sections' => ["class:section"], 'at'] or null. */
    public static function released(): ?array
    {
        $r = json_decode((string) DB::table('settings')->where('type', self::KEY)->value('description'), true);

        return is_array($r) && !empty($r['exam']) ? $r : null;
    }

    /** Reports of this exam are released: for the whole school, or for one class section. */
    public static function release(int $examId, string $year, ?int $classId = null, ?int $sectionId = null): void
    {
        $r = self::released();
        if (!$r || (int) $r['exam'] !== $examId || $r['year'] !== $year) $r = ['year' => $year, 'exam' => $examId, 'all' => false, 'sections' => [], 'at' => now()->toDateTimeString()];
        if ($classId === null) $r['all'] = true;
        else $r['sections'] = array_values(array_unique(array_merge($r['sections'], [$classId.':'.$sectionId])));
        DB::table('settings')->updateOrInsert(['type' => self::KEY], ['description' => json_encode($r)]);
    }

    /** A payment was recorded for this student: check after it is saved and the page has answered. */
    public static function afterPayment(int $studentId): void
    {
        static $queued = [];
        if (isset($queued[$studentId]) || !self::released()) return;
        $queued[$studentId] = true;
        DB::afterCommit(function () use ($studentId, &$queued) {
            unset($queued[$studentId]);
            dispatch(function () use ($studentId) {
                try {
                    self::deliver($studentId);
                } catch (Throwable $e) {
                    report($e);
                }
            })->afterResponse();
        });
    }

    /** This term's exam (not the test exam). */
    public static function currentExam()
    {
        $year = \App\Helpers\Qs::getCurrentSession();

        // This term's exam once it has results; until then the last term's (its reports still go out after the term moves on).
        return DB::table('exams')->where('year', $year)->where('term', '<=', Fees::termNow($year))->where('name', '!=', 'TEST EXAM')
            ->whereExists(function ($q) { $q->select(DB::raw(1))->from('exam_records')->whereColumn('exam_records.exam_id', 'exams.id'); })
            ->orderByDesc('term')->orderBy('id')->first();
    }

    /** For the student's payments page: this term's report, when the student has a result, and when it last went to the parents. */
    public static function forStudent(int $studentId): ?array
    {
        $exam = self::currentExam();
        if (!$exam || !ExamRecord::where(['exam_id' => $exam->id, 'year' => $exam->year, 'student_id' => $studentId])->exists()) return null;
        $sent = NotificationLog::where(['student_id' => $studentId, 'kind' => 'report', 'status' => 'sent'])->where('created_at', '>=', $exam->created_at ?: '2000-01-01')->max('created_at');

        return ['exam' => $exam->name, 'sent' => $sent ? (string) $sent : null];
    }

    /** The accountant sends this term's report card now: fees paid in full and marks approved. Returns [ok, message]. */
    public static function sendNow(int $studentId): array
    {
        $exam = self::currentExam();
        $exr = $exam ? ExamRecord::where(['exam_id' => $exam->id, 'year' => $exam->year, 'student_id' => $studentId])->orderByDesc('id')->first() : null;
        if (!$exr) return [false, 'There is no report card for this term yet.'];
        $sr = StudentRecord::where('user_id', $studentId)->with(['user', 'my_parent'])->first();
        if (!$sr) return [false, 'Student not found.'];
        if (MarkApprovals::unapproved($exam->id, $exr->my_class_id, $exr->section_id, $exam->year)) return [false, 'Not sent: the marks of this class are not approved yet.'];
        $owed = Fees::owedForReport($studentId, (int) $exam->id);
        if ($owed > 0) return [false, 'Not sent: '.$sr->user->name.' still owes GHS '.Money::fmt($owed).'.'];

        $c = app(MarkController::class);
        $r = collect((function ($sr, $examId, $year) { return $this->sendReport($sr, $examId, $year); })->call($c, $sr, (int) $exam->id, $exam->year));
        $sent = $r->where('status', 'sent')->count();

        return $sent ? [true, 'Report card sent to the parent.'] : [false, 'Not sent: '.($r->pluck('error')->filter()->first() ?: 'no parent contact on record.')];
    }

    /** Send the student's released report if everything is in order. Returns why not, or 'sent'. */
    public static function deliver(int $studentId, ?callable $send = null): string
    {
        $r = self::released();
        if (!$r) return 'not released';
        $exr = ExamRecord::where(['exam_id' => $r['exam'], 'year' => $r['year'], 'student_id' => $studentId])->orderByDesc('id')->first();
        if (!$exr) return 'no result';
        if (!$r['all'] && !in_array($exr->my_class_id.':'.$exr->section_id, $r['sections'], true)) return 'not released';
        $sr = StudentRecord::where(['user_id' => $studentId, 'grad' => 0])->with(['user', 'my_parent'])->first();
        if (!$sr) return 'no student';
        if (MarkApprovals::unapproved($r['exam'], $exr->my_class_id, $exr->section_id, $r['year'])) return 'unapproved';
        if (Fees::owedForReport($studentId, (int) $r['exam']) > 0) return 'owing';
        if (NotificationLog::where(['student_id' => $studentId, 'kind' => 'report', 'status' => 'sent'])->where('created_at', '>=', $r['at'])->exists()) return 'already';

        $send = $send ?: function (StudentRecord $sr, int $examId, string $year) {
            $c = app(MarkController::class);

            return (function ($sr, $examId, $year) { return $this->sendReport($sr, $examId, $year); })->call($c, $sr, $examId, $year);
        };
        $send($sr, (int) $r['exam'], $r['year']);

        return 'sent';
    }
}
