<?php

namespace App\Http\Controllers;

use App\Http\Controllers\SupportTeam\MarkController;
use App\Models\ExamRecord;
use App\Models\StudentRecord;
use App\Support\Fees;
use App\Support\MarkApprovals;
use App\Support\School;
use Illuminate\Support\Facades\DB;

/**
 * A child's report card opened from the link in the parent's SMS. No login: the URL is signed and expires
 * (route middleware "signed"). The same rules as sending: marks approved, and fees up to the report's term paid.
 */
class ReportLinkController extends Controller
{
    public function show($student, $exam)
    {
        $sr = StudentRecord::where('user_id', (int) $student)->with(['user', 'my_parent'])->first();
        $ex = DB::table('exams')->find((int) $exam);
        $exr = $sr && $ex ? ExamRecord::where(['exam_id' => $ex->id, 'year' => $ex->year, 'student_id' => $sr->user_id])->orderByDesc('id')->first() : null;
        abort_unless($exr, 404);

        if (MarkApprovals::unapproved($ex->id, $exr->my_class_id, $exr->section_id, $ex->year)) {
            return $this->notice('This report card is not ready yet.');
        }
        if (School::has('report_after_fees_cleared') && Fees::owedForReport($sr->user_id, (int) $ex->id) > 0) {
            return $this->notice('This report card will be available once the fees are paid.');
        }

        $pdf = (function ($sr, $exam, $year) {
            $d = $this->reportData($sr->user_id, $exam, $year);

            return \App\Support\Pdf::loadView('pages.support_team.marks.print.index', $d + ['pdf' => true])->output();
        })->call(app(MarkController::class), $sr, (int) $ex->id, $ex->year);
        $file = 'Report-'.preg_replace('/[^A-Za-z0-9]+/', '-', $sr->user->name.' '.$ex->name).'.pdf';

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$file.'"', 'Cache-Control' => 'private, no-store']);
    }

    protected function notice(string $text)
    {
        $school = e(\App\Helpers\Qs::getSystemName());

        return response('<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1"><title>'.$school.'</title>'
            .'<div style="font-family:system-ui,sans-serif;max-width:32rem;margin:15vh auto;padding:1.5rem;text-align:center">'
            .'<h1 style="font-size:1.25rem">'.$school.'</h1><p style="color:#555">'.e($text).'</p></div>', 200);
    }
}
