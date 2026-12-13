<?php

namespace App\Support;

use App\Models\Exam;
use Illuminate\Support\Facades\DB;

/**
 * Positions within a section, and what happens to results when a student changes class or section.
 * Results are never deleted: a student who moves keeps them in the class where they were earned.
 */
class Positions
{
    /** A mark with something in it: a score, or a total for any term. */
    public static function scored($q)
    {
        return $q->where(function ($w) {
            foreach (['tca', 'exm', 'tex1', 'tex2', 'tex3'] as $c) $w->orWhereNotNull($c);
        });
    }

    /** Students whose result for this exam is now in another class or section (a newer record): not ranked here. */
    public static function movedOn(int $examId, int $classId, int $sectionId, string $year): array
    {
        $records = DB::table('exam_records')->where(['exam_id' => $examId, 'year' => $year])
            ->whereIn('student_id', DB::table('exam_records')->where(['exam_id' => $examId, 'year' => $year, 'my_class_id' => $classId, 'section_id' => $sectionId])->select('student_id'))
            ->orderBy('id')->get(['student_id', 'my_class_id', 'section_id']);

        return $records->groupBy('student_id')->filter(function ($g) use ($classId, $sectionId) {
            return (int) $g->last()->my_class_id !== $classId || (int) $g->last()->section_id !== $sectionId;
        })->keys()->all();
    }

    /** Rank one subject sheet. Equal marks share a position; no mark, no position. Returns how many changed. */
    public static function subject(Exam $exam, int $classId, int $sectionId, int $subjectId, string $year, bool $save = true): int
    {
        $tex = 'tex'.$exam->term;
        $marks = DB::table('marks')->where(['exam_id' => $exam->id, 'my_class_id' => $classId, 'section_id' => $sectionId, 'subject_id' => $subjectId, 'year' => $year])
            ->whereNotIn('student_id', self::movedOn($exam->id, $classId, $sectionId, $year))->get(['id', 'sub_pos', $tex]);
        $scores = $marks->pluck($tex)->filter(function ($v) { return $v !== null; });
        $changed = 0;
        foreach ($marks as $m) {
            $pos = $m->$tex === null ? null : $scores->filter(function ($v) use ($m, $tex) { return $v > $m->$tex; })->count() + 1;
            if (($m->sub_pos === null ? null : (int) $m->sub_pos) === $pos) continue;
            $changed++;
            if ($save) DB::table('marks')->where('id', $m->id)->update(['sub_pos' => $pos]);
        }

        return $changed;
    }

    /** Overall positions of a section, by the total of the subjects on the report. */
    public static function overall(Exam $exam, int $classId, int $sectionId, string $year): void
    {
        $where = ['exam_id' => $exam->id, 'my_class_id' => $classId, 'section_id' => $sectionId, 'year' => $year];
        $out = self::movedOn($exam->id, $classId, $sectionId, $year);
        $totals = DB::table('marks')->where($where)->whereNotIn('student_id', $out)->whereNotIn('subject_id', ReportSubjects::hiddenIds())
            ->groupBy('student_id')->select('student_id', DB::raw('sum(tex'.(int) $exam->term.') as t'))->pluck('t', 'student_id')->map(function ($t) { return (float) $t; });
        foreach ($totals as $student => $t) {
            DB::table('exam_records')->where($where)->where('student_id', $student)
                ->update(['pos' => $totals->filter(function ($x) use ($t) { return $x > $t; })->count() + 1]);
        }
    }

    /** Every subject and the overall positions of a section for an exam. */
    public static function section(Exam $exam, int $classId, int $sectionId, string $year): void
    {
        foreach (DB::table('marks')->where(['exam_id' => $exam->id, 'my_class_id' => $classId, 'section_id' => $sectionId, 'year' => $year])->distinct()->pluck('subject_id') as $subject) {
            self::subject($exam, $classId, $sectionId, (int) $subject, $year);
        }
        self::overall($exam, $classId, $sectionId, $year);
    }

    /**
     * A student changed class or section during the year. Results stay where they were earned; a move to another
     * section of the same class takes this term's results along (same subjects). Only rows with nothing entered
     * are cleared. Both sections are ranked again at once.
     */
    public static function studentMoved(int $studentId, int $fromClass, int $fromSection, int $toClass, int $toSection, string $year): void
    {
        if ($fromClass === $toClass && $fromSection === $toSection) return;
        DB::transaction(function () use ($studentId, $fromClass, $fromSection, $toClass, $toSection, $year) {
            $now = Fees::termNow($year);
            foreach (Exam::where('year', $year)->get() as $exam) {
                $here = ['student_id' => $studentId, 'exam_id' => $exam->id, 'year' => $year, 'my_class_id' => $fromClass, 'section_id' => $fromSection];
                if (!DB::table('marks')->where($here)->exists() && !DB::table('exam_records')->where($here)->exists()) continue;
                $there = ['my_class_id' => $toClass, 'section_id' => $toSection] + $here;
                $free = !DB::table('marks')->where($there)->exists() && !DB::table('exam_records')->where($there)->exists();

                if ($fromClass === $toClass && (int) $exam->term >= $now && $free) {
                    DB::table('marks')->where($here)->update(['section_id' => $toSection]);
                    DB::table('exam_records')->where($here)->update(['section_id' => $toSection]);
                    self::section($exam, $toClass, $toSection, $year);
                } else {
                    DB::table('marks')->where($here)->whereNotIn('id', self::scored(DB::table('marks')->where($here))->pluck('id'))->delete();
                    if (!DB::table('marks')->where($here)->exists()) self::withoutRemarks(DB::table('exam_records')->where($here))->delete();
                }
                self::section($exam, $fromClass, $fromSection, $year);
            }
        });
    }

    /** Exam records nobody has written anything on. */
    protected static function withoutRemarks($q)
    {
        foreach (['t_comment', 'p_comment', 'conduct', 'interests', 'assessments', 'benchmarks', 'af', 'ps'] as $c) {
            $q->where(function ($w) use ($c) { $w->whereNull($c)->orWhereIn($c, ['', '[]', '{}']); });
        }

        return $q;
    }

    /** Are there results (scores or remarks) under this class, section, subject or exam? These are never deleted. */
    public static function hasResults(string $column, int $id): bool
    {
        if (self::scored(DB::table('marks')->where($column, $id))->exists()) return true;
        if ($column === 'subject_id') return false;
        $all = DB::table('exam_records')->where($column, $id)->count();

        return $all > 0 && self::withoutRemarks(DB::table('exam_records')->where($column, $id))->count() < $all;
    }
}
