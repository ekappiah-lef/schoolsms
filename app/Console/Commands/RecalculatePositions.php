<?php

namespace App\Console\Commands;

use App\Models\Exam;
use App\Support\Positions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Work out the stored subject positions again, each within the student's own section. Only positions change. */
class RecalculatePositions extends Command
{
    protected $signature = 'marks:positions {--dry-run : Show what would change, without saving}';

    protected $description = 'Recalculate subject positions within each section';

    public function handle()
    {
        $changed = 0;
        $total = DB::table('marks')->count();
        DB::transaction(function () use (&$changed) {
            foreach (Exam::all() as $exam) {
                foreach (DB::table('marks')->where('exam_id', $exam->id)->distinct()->get(['my_class_id', 'section_id', 'subject_id', 'year']) as $s) {
                    $changed += Positions::subject($exam, (int) $s->my_class_id, (int) $s->section_id, (int) $s->subject_id, $s->year, !$this->option('dry-run'));
                }
            }
        });
        $this->info(($this->option('dry-run') ? 'Would change' : 'Changed')." {$changed} of {$total} positions.");

        return 0;
    }
}
