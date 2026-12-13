<?php

namespace App\Console\Commands;

use App\Models\Exam;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Work out the stored subject positions again, each within the student's own section. Only positions change. */
class RecalculatePositions extends Command
{
    protected $signature = 'marks:positions {--dry-run : Show what would change, without saving}';

    protected $description = 'Recalculate subject positions within each section';

    public function handle()
    {
        $changed = $total = 0;
        DB::transaction(function () use (&$changed, &$total) {
            foreach (Exam::all() as $exam) {
                $tex = 'tex'.$exam->term;
                $sheets = DB::table('marks')->where('exam_id', $exam->id)->get(['id', 'my_class_id', 'section_id', 'subject_id', 'year', 'sub_pos', $tex])
                    ->groupBy(function ($m) { return implode(':', [$m->my_class_id, $m->section_id, $m->subject_id, $m->year]); });
                foreach ($sheets as $sheet) {
                    $scores = $sheet->pluck($tex)->filter(function ($v) { return $v !== null; });
                    foreach ($sheet as $m) {
                        $total++;
                        $pos = $m->$tex === null ? null : $scores->filter(function ($v) use ($m, $tex) { return $v > $m->$tex; })->count() + 1;
                        if (($m->sub_pos === null ? null : (int) $m->sub_pos) === $pos) continue;
                        $changed++;
                        if (!$this->option('dry-run')) DB::table('marks')->where('id', $m->id)->update(['sub_pos' => $pos]);
                    }
                }
            }
        });
        $this->info(($this->option('dry-run') ? 'Would change' : 'Changed')." {$changed} of {$total} positions.");

        return 0;
    }
}
