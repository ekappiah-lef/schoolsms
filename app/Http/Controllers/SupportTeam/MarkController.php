<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Helpers\Mk;
use App\Helpers\Ui;
use App\Support\ClassOrder;
use App\Support\TeacherScope;
use App\Http\Requests\Mark\MarkSelector;
use App\Models\Setting;
use App\Repositories\ExamRepo;
use App\Repositories\MarkRepo;
use App\Repositories\MyClassRepo;
use App\Http\Controllers\Controller;
use App\Repositories\StudentRepo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

class MarkController extends Controller
{
    protected $my_class, $exam, $student, $year, $user, $mark;

    public function __construct(MyClassRepo $my_class, ExamRepo $exam, StudentRepo $student, MarkRepo $mark)
    {
        $this->exam =  $exam;
        $this->mark =  $mark;
        $this->student =  $student;
        $this->my_class =  $my_class;
        $this->year =  Qs::getSetting('current_session');

       // $this->middleware('teamSAT', ['except' => ['show', 'year_selected', 'year_selector', 'print_view'] ]);
    }

    public function index()
    {
        $d['exams'] = $this->exam->getExam(['year' => $this->year]);
        $d['my_classes'] = $this->my_class->all();
        $d['sections'] = $this->my_class->getAllSections();
        $d['subjects'] = $this->my_class->getAllSubjects();
        $d['selected'] = false;

        return Ui::render('Marks/Index', function () use ($d) {
            return $this->selectorProps($d['exams'], null);
        }, 'pages.support_team.marks.index', $d);
    }

    /** Options for the exam/class/section/subject picker (sections & subjects load per class via /ajax). */
    protected function selectorProps($exams, ?array $current): array
    {
        $noMarks = \App\Support\ReportTemplate::benchmarkClassIds();

        return [
            'session' => $this->year,
            'current' => $current,
            'exams' => $exams->map(function ($e) {
                return ['id' => $e->id, 'name' => $e->name, 'term' => $e->term];
            })->values(),
            'classes' => ClassOrder::sort($this->my_class->all())->filter(function ($c) use ($noMarks) {
                return !in_array((int) $c->id, $noMarks, true) && (!TeacherScope::applies() || in_array((int) $c->id, TeacherScope::markClassIds(), true));
            })->map(function ($c) {
                return ['id' => $c->id, 'name' => $c->name];
            })->values(),
            'urls' => [
                'select' => route('marks.selector'),
                'classSubjects' => route('get_class_subjects', ':id'),
            ],
        ];
    }

    public function year_selector($student_id)
    {
        if (!Ui::isClassic()) {
            $years = $this->exam->getExamYears($student_id);
            if ($this->student->exists($student_id) && $years->count()) {
                return redirect()->route('marks.show', [Qs::hash($student_id), $years->sortByDesc('year')->first()->year]);
            }
            if ($this->student->exists($student_id)) {
                return back()->with('flash_danger', 'No results have been entered for '.optional(\App\User::find($student_id))->name.' yet.');
            }
            return $this->noStudentRecord();
        }

       return $this->verifyStudentExamYear($student_id);
    }

    public function year_selected(Request $req, $student_id)
    {
        if(!$this->verifyStudentExamYear($student_id, $req->year)){
            return $this->noStudentRecord();
        }

        $student_id = Qs::hash($student_id);
        return redirect()->route('marks.show', [$student_id, $req->year]);
    }

    public function show($student_id, $year)
    {
        $own = \App\Models\StudentRecord::where('user_id', $student_id)->first();
        if ($own && !TeacherScope::canSeeStudent($own)) {
            return redirect(route('dashboard'))->with('pop_error', 'You can only view results for students in your own class.');
        }
        /* Prevent Other Students/Parents from viewing Result of others */
        if(Auth::user()->id != $student_id && !Qs::userIsTeamSAT() && !Qs::userIsMyChild($student_id, Auth::user()->id)){
            return redirect(route('dashboard'))->with('pop_error', __('msg.denied'));
        }

        // Locked results (Settings) are hidden from parents and students until unlocked; result pins are not used.
        if(Mk::examIsLocked() && !Qs::userIsTeamSAT()){
            return redirect()->route('dashboard')->with('pop_error', 'Results have not been released yet.');
        }

        if(!$this->verifyStudentExamYear($student_id, $year)){
            return $this->noStudentRecord();
        }

        // Schools with report_after_fees_cleared: parents and students see results once fees are paid.
        if (!Qs::userIsTeamSAT() && $this->owedBeforeReport((int) $student_id, (int) $exam_id) > 0) {
            return redirect()->route('dashboard')->with('pop_error', 'The report is available once the fees are paid.');
        }

        $wh = ['student_id' => $student_id, 'year' => $year ];
        $d['marks'] = $this->exam->getMark($wh);
        $d['exam_records'] = $exr = $this->exam->getRecord($wh);
        $d['exams'] = $this->exam->getExam(['year' => $year]);
        $d['sr'] = $this->student->getRecord(['user_id' => $student_id])->first();
        $d['my_class'] = $mc = $this->my_class->getMC(['id' => $exr->sortBy('id')->last()->my_class_id])->first();
        $d['class_type'] = $this->my_class->findTypeByClass($mc->id);
        $d['subjects'] = $this->my_class->findSubjectByClass($mc->id);
        $d['year'] = $year;
        $d['student_id'] = $student_id;
        $d['skills'] = $this->exam->getSkillByClassType() ?: NULL;
        //$d['ct'] = $d['class_type']->code;
        //$d['mark_type'] = Qs::getMarkType($d['ct']);

        return Ui::render('Marks/Sheet', function () use ($d, $student_id, $year) { return $this->sheetProps($d, $student_id, $year); }, 'pages.support_team.marks.show.index', $d);
    }

    /** A student's results for one year: every exam with subject scores, comments and skill ratings. */
    protected function sheetProps(array $d, $student_id, $year): array
    {
        $sr = $d['sr'];
        $hash = Qs::hash($student_id);
        $skills = $d['skills'] ?: collect();
        $ratings = function ($csv, $n) { $v = $csv ? explode(',', $csv) : []; return array_map(function ($i) use ($v) { return isset($v[$i]) && $v[$i] !== '' ? (int) $v[$i] : null; }, range(0, max($n - 1, -1))); };
        // Rating items come from the report-card design of the student's class type.
        $ctId = optional($d['class_type'])->id;
        $clsId = (int) optional($d['my_class'])->id;
        $af = collect(\App\Support\ReportTemplate::items($ctId, 'af', $clsId));
        $ps = collect(\App\Support\ReportTemplate::items($ctId, 'ps', $clsId));

        $exams = [];
        foreach ($d['exams']->sortBy('term') as $ex) {
            // One result per exam: the newest, with the subjects and marks of the class it belongs to.
            foreach ($d['exam_records']->where('exam_id', $ex->id)->sortBy('id')->slice(-1) as $exr) {
                $tex = 'tex'.$ex->term;
                $classSubjects = (int) $exr->my_class_id === $clsId ? $d['subjects'] : $this->my_class->findSubjectByClass($exr->my_class_id);
                $exams[] = [
                    'id' => $ex->id, 'name' => $ex->name, 'term' => (int) $ex->term,
                    'subjects' => \App\Support\School::orderSubjects(\App\Support\ReportSubjects::filter($classSubjects)->values())->map(function ($sub) use ($d, $ex, $tex) {
                        $mk = $d['marks']->where('subject_id', $sub->id)->where('exam_id', $ex->id)->first();
                        return [
                            'name' => $sub->name, 'group' => \App\Support\School::subjectGroup($sub),
                            'scores' => \App\Support\Assessment::summary($mk), 'total' => $mk->$tex ?? null,
                            'grade' => optional(optional($mk)->grade)->name, 'remark' => optional(optional($mk)->grade)->remark,
                            'pos' => $mk && $mk->grade ? $mk->sub_pos : null,
                        ];
                    })->values(),
                    'total' => $exr->total, 'ave' => $exr->ave, 'class_ave' => $exr->class_ave,
                    'pos' => \App\Support\School::has('subject_positions_only') ? null : $exr->pos,
                    't_comment' => $exr->t_comment, 'p_comment' => $exr->p_comment, 'conduct' => $exr->conduct, 'interests' => $exr->interests, 'assessments' => (object) json_decode((string) $exr->assessments, true),
                    'af' => $ratings($exr->af, $af->count()), 'ps' => $ratings($exr->ps, $ps->count()),
                    'urls' => [
                        'print' => route('marks.print', [$hash, $ex->id, $year]),
                        'email' => Qs::userIsTeamSAT() ? route('marks.email_report', [$hash, $ex->id, $year]) : null,
                        'sms' => Qs::userIsTeamSAT() ? route('marks.sms_report', [$hash, $ex->id, $year]) : null,
                        'comment' => route('marks.comment_update', $exr->id),
                        'af' => route('marks.skills_update', ['AF', $exr->id]),
                        'ps' => route('marks.skills_update', ['PS', $exr->id]),
                    ],
                ];
            }
        }

        return [
            'student' => [
                'name' => $sr->user->name, 'photo' => $sr->user->photo, 'adm_no' => $sr->adm_no,
                'class' => trim(optional($d['my_class'])->name.' '.optional($sr->section)->name),
                'profile' => Qs::userIsTeamSAT() || Qs::userIsMyChild($student_id, Auth::id()) ? route('students.show', Qs::hash($sr->id)) : null,
                // Parents' numbers, for sending the report link by SMS.
                'phones' => Qs::userIsTeamSAT() ? collect(\App\Support\Notices::recipients($sr)['phones'])->map(function ($p) { return strpos($p, '233') === 0 ? '0'.substr($p, 3) : $p; })->values() : [],
            ],
            'year' => $year,
            'years' => $this->exam->getExamYears($student_id)->pluck('year')->sort()->reverse()->values()->map(function ($y) use ($hash) {
                return ['value' => $y, 'url' => route('marks.show', [$hash, $y])];
            }),
            'exams' => $exams,
            'scoreColumns' => \App\Support\Assessment::summaryColumns(),
            'skills' => ['af' => $af, 'ps' => $ps],
            'canComment' => Qs::userIsTeamSAT(),
            'canHeadComment' => Qs::userIsAcademicLead(),
            'assessmentNames' => \App\Support\ReportTemplate::for($ctId, $clsId)['assessments'] ?? [],
            'choices' => \App\Support\ReportTemplate::choices(\App\Support\ReportTemplate::for($ctId, $clsId)),
            'extraFields' => collect(['conduct', 'interests'])->filter(function ($k) use ($ctId, $clsId) { return !empty(\App\Support\ReportTemplate::for($ctId, $clsId)['comments'][$k]); })->mapWithKeys(function ($k) use ($ctId, $clsId) { return [$k => \App\Support\ReportTemplate::for($ctId, $clsId)['comments'][$k.'_label']]; }),
        ];
    }

    public function print_view($student_id, $exam_id, $year)
    {
        \App\Support\SchoolCalendar::syncDaily();
        /* Prevent Other Students/Parents from viewing Result of others */
        if(Auth::user()->id != $student_id && !Qs::userIsAcademicLead() && !Qs::userIsMyChild($student_id, Auth::user()->id)){
            return redirect(route('dashboard'))->with('pop_error', __('msg.denied'));
        }

        // Locked results (Settings) are hidden from parents and students until unlocked; result pins are not used.
        if(Mk::examIsLocked() && !Qs::userIsTeamSAT()){
            return redirect()->route('dashboard')->with('pop_error', 'Results have not been released yet.');
        }

        if(!$this->verifyStudentExamYear($student_id, $year)){
            return $this->noStudentRecord();
        }

        if (!Qs::userIsTeamSAT() && $this->owedBeforeReport((int) $student_id, (int) $exam_id) > 0) {
            return redirect()->route('dashboard')->with('pop_error', 'The report is available once the fees are paid.');
        }

        // Parents and students see a report only once the HOD has approved every subject's marks.
        $exr = $this->exam->getRecord(['student_id' => $student_id, 'exam_id' => $exam_id, 'year' => $year])->first();
        if ($exr && !Qs::userIsTeamSAT() && \App\Support\MarkApprovals::unapproved($exam_id, $exr->my_class_id, $exr->section_id, $year)) {
            return redirect()->route('dashboard')->with('pop_error', 'Results have not been released yet.');
        }

        return view('pages.support_team.marks.print.index', $this->reportData($student_id, $exam_id, $year));
    }

    /** Everything the report sheet (print view / emailed PDF) needs for one student and exam. */
    protected function reportData($student_id, $exam_id, $year): array
    {
        $wh = ['student_id' => $student_id, 'exam_id' => $exam_id, 'year' => $year ];
        $d['exr'] = $exr = $this->exam->latestRecord($student_id, $exam_id, $year);
        $d['marks'] = $mks = $this->exam->getMark($wh + ['my_class_id' => $exr->my_class_id]);
        $d['my_class'] = $mc = $this->my_class->find($exr->my_class_id);
        $d['section_id'] = $exr->section_id;
        $d['ex'] = $exam = $this->exam->find($exam_id);
        $d['tex'] = 'tex'.$exam->term;
        $d['sr'] = $sr =$this->student->getRecord(['user_id' => $student_id])->first();
        $d['class_type'] = $this->my_class->findTypeByClass($mc->id);
        $d['subjects'] = $this->my_class->findSubjectByClass($mc->id);

        $d['ct'] = $ct = $d['class_type']->code;
        $d['year'] = $year;
        $d['student_id'] = $student_id;
        $d['exam_id'] = $exam_id;

        // Next term fees: from Fee setup and the student's own bills (not typed in Settings).
        $d['nextFees'] = $sr ? \App\Support\Fees::nextTermFees($sr, $year, (int) $exam->term) : null;

        // The report-card design for this class type, and attendance for the exam's term.
        $d['tpl'] = \App\Support\ReportTemplate::for(optional($d['class_type'])->id, (int) $mc->id);
        $detailed = in_array($d['tpl']['layout'] ?? 'standard', ['detailed', 'benchmarks'], true);
        $d['extra'] = $detailed ? \App\Support\ReportCard::extras($exr, $sr, $exam, $year) : [];
        $d['attendance'] = null;
        // Terms before the school started taking attendance here (setting report_attendance_from, "year:term") show N/A.
        $since = (string) \Illuminate\Support\Facades\DB::table('settings')->where('type', 'report_attendance_from')->value('description');
        if (($d['tpl']['attendance'] || $detailed) && $exam->term && $since && $year.':'.$exam->term < $since) {
            $d['attendance'] = ['na' => true];
        } elseif (($d['tpl']['attendance'] || $detailed) && $exam->term) {
            [$from, $to] = \App\Support\FinancePeriod::termRange((int) substr($year, 0, 4), (int) $exam->term);
            $att = \Illuminate\Support\Facades\DB::table('attendances')->where('student_id', $student_id)->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->selectRaw("count(*) as days, sum(status = 'present') as present, sum(status = 'late') as late, sum(status = 'absent') as absent")->first();
            $d['attendance'] = ['days' => (int) $att->days, 'present' => (int) $att->present + (int) $att->late, 'late' => (int) $att->late, 'absent' => (int) $att->absent];
        }

        $d['skills'] = $this->exam->getSkillByClassType() ?: NULL;
        $d['s'] = Setting::all()->flatMap(function($s){
            return [$s->type => $s->description];
        });

        //$d['mark_type'] = Qs::getMarkType($ct);

        return $d;
    }

    /** Email a student's report sheet (PDF) for one exam to the parents, with an SMS heads-up. */
    /** Text the parents (or the numbers typed in) a link to a student's report card for one exam. Same rules as email. */
    public function sms_report($student_id, $exam_id, $year)
    {
        $sr = $this->student->getRecord(['user_id' => $student_id])->first();
        if (!$sr || (TeacherScope::applies() && !in_array((int) $sr->section_id, TeacherScope::ownSectionIds(), true))) {
            return Qs::json('You can only send reports for students in your own class.', false);
        }
        if (!$this->exam->getRecord(['student_id' => $student_id, 'exam_id' => $exam_id, 'year' => $year])->first()) {
            return Qs::json('There is no result for this exam yet.', false);
        }
        $exr = $this->exam->latestRecord($student_id, $exam_id, $year);
        if (\App\Support\MarkApprovals::unapproved($exam_id, $exr->my_class_id, $exr->section_id, $year)) {
            return Qs::json('Not sent: the HOD has not approved the marks of this class yet.', false);
        }
        if ($owed = $this->owedBeforeReport((int) $student_id, (int) $exam_id)) {
            return Qs::json('Not sent: '.$sr->user->name.' still owes GHS '.\App\Support\Money::fmt($owed).'. The report can be sent once fees are paid; the bill can be sent now.', false);
        }
        $phones = collect(preg_split('/[,;\s]+/', (string) request('phones')))->map(function ($p) { return \App\Support\Notices::normalisePhone($p); })->filter()->unique()->values()->all();
        if (!$phones) {
            return Qs::json('Enter a phone number.', false);
        }
        $r = collect(\App\Support\Notices::sendReportLink($sr, (int) $exam_id, '', $phones));
        foreach ($r as $x) {
            \App\Models\NotificationLog::create(['student_id' => $sr->user_id, 'channel' => 'sms', 'kind' => 'report', 'recipient' => $x['recipient'], 'status' => $x['status'], 'error' => $x['error'] ? mb_substr($x['error'], 0, 1000) : null]);
        }
        $sent = $r->where('status', 'sent')->count();
        $failed = $r->where('status', 'failed');

        return Qs::json($sent ? 'Report link sent by SMS to '.$sent.' number'.($sent === 1 ? '' : 's').'.'.($failed->count() ? ' Not sent to '.$failed->pluck('recipient')->implode(', ').'.' : '') : 'SMS not sent: '.rtrim($failed->pluck('error')->filter()->first() ?: 'unknown error', '.').'.', (bool) $sent);
    }

    public function email_report($student_id, $exam_id, $year)
    {
        $sr = $this->student->getRecord(['user_id' => $student_id])->first();
        if (!$sr || (TeacherScope::applies() && !in_array((int) $sr->section_id, TeacherScope::ownSectionIds(), true))) {
            return Qs::json('You can only send reports for students in your own class.', false);
        }
        if (!$this->exam->getRecord(['student_id' => $student_id, 'exam_id' => $exam_id, 'year' => $year])->first()) {
            return Qs::json('There is no result for this exam yet.', false);
        }
        $exr = $this->exam->latestRecord($student_id, $exam_id, $year);
        if (\App\Support\MarkApprovals::unapproved($exam_id, $exr->my_class_id, $exr->section_id, $year)) {
            return Qs::json('Not sent: the HOD has not approved the marks of this class yet.', false);
        }
        if ($owed = $this->owedBeforeReport((int) $student_id, (int) $exam_id)) {
            return Qs::json('Not sent: '.$sr->user->name.' still owes GHS '.\App\Support\Money::fmt($owed).'. The report can be sent once fees are paid; the bill can be sent now.', false);
        }
        $r = collect($this->sendReport($sr, $exam_id, $year, false));   // email only
        $sent = $r->where('status', 'sent')->count();

        return Qs::json($sent ? 'Report emailed to '.$r->where('status', 'sent')->pluck('recipient')->implode(', ').'.' : 'Report not sent: '.($r->pluck('error')->filter()->first() ?: 'no parent contact on record.'), (bool) $sent);
    }

    /** Email every report sheet of a class section for one exam. */
    public function email_class_reports($exam_id, $class_id, $section_id)
    {
        if (TeacherScope::applies() && !in_array((int) $section_id, TeacherScope::ownSectionIds(), true)) {
            return Qs::json('You can only send reports for your own class.', false);
        }
        if (\App\Support\MarkApprovals::unapproved($exam_id, $class_id, $section_id, $this->year)) {
            return Qs::json('Not sent: the HOD has not approved the marks of this class yet.', false);
        }
        $records = $this->exam->getRecord(['exam_id' => $exam_id, 'my_class_id' => $class_id, 'section_id' => $section_id, 'year' => $this->year])
            ->whereNotIn('student_id', \App\Support\Positions::movedOn((int) $exam_id, (int) $class_id, (int) $section_id, $this->year));
        $sent = 0;
        $held = 0;
        $owing = 0;
        \App\Support\ReportRelease::release((int) $exam_id, $this->year, (int) $class_id, (int) $section_id);
        foreach ($records as $exr) {
            $sr = $this->student->getRecord(['user_id' => $exr->student_id])->first();
            if (!$sr) continue;
            if ($this->owedBeforeReport((int) $exr->student_id, (int) $exam_id)) { $owing++; continue; }
            collect($this->sendReport($sr, $exam_id, $this->year, false))->where('status', 'sent')->count() ? $sent++ : $held++;
        }

        return Qs::json("Reports sent for {$sent} of ".count($records).' students'.($owing ? " ({$owing} not sent: fees owing)" : '').($held ? " ({$held} not sent: demo mode or no contact)" : '').'.', true);
    }

    /** Schools with report_after_fees_cleared: what the student still owes (0 when clear, or when the switch is off). */
    protected function owedBeforeReport(int $studentId, ?int $examId = null): float
    {
        if (!\App\Support\School::has('report_after_fees_cleared')) return 0.0;

        return \App\Support\Fees::owedForReport($studentId, $examId);
    }

    /**
     * Every report card for an exam to the parents (vacation day): held while the pupil owes fees or the
     * marks of their class are not approved. Returns the counts.
     */
    public function sendTermReports(int $examId, string $year): array
    {
        $n = ['sent' => 0, 'owing' => 0, 'unapproved' => 0, 'failed' => 0];
        \App\Support\ReportRelease::release($examId, $year);
        foreach (\App\Models\ExamRecord::where(['exam_id' => $examId, 'year' => $year])->orderBy('id')->get()->keyBy('student_id') as $exr) {
            $sr = $this->student->getRecord(['user_id' => $exr->student_id])->first();
            if (!$sr) continue;
            if (\App\Support\MarkApprovals::unapproved($examId, $exr->my_class_id, $exr->section_id, $year)) { $n['unapproved']++; continue; }
            if ($this->owedBeforeReport((int) $sr->user_id, $examId) > 0) { $n['owing']++; continue; }
            try {
                $sent = collect($this->sendReport($sr, $examId, $year))->where('status', 'sent')->count();
            } catch (\Throwable $e) {
                $sent = 0;
            }
            $sent ? $n['sent']++ : $n['failed']++;
        }

        return $n;
    }

    protected function sendReport($sr, $exam_id, $year, bool $sms = true): array
    {
        $d = $this->reportData($sr->user_id, $exam_id, $year);
        $pdf = \App\Support\Pdf::loadView('pages.support_team.marks.print.index', $d + ['pdf' => true])->output();

        return \App\Support\Notices::sendReport($sr, $d['ex']->name.' '.$year, $pdf, $sms);
    }

    public function selector(MarkSelector $req)
    {
        if (!TeacherScope::canMark((int) $req->my_class_id, (int) $req->section_id, (int) $req->subject_id)) {
            return back()->with('pop_error', 'You can only enter marks for your own class, or for the subjects you teach.');
        }
        if (in_array((int) $req->my_class_id, \App\Support\ReportTemplate::benchmarkClassIds(), true)) {
            return back()->with('pop_error', 'This class has no marks entry. Its report is written from the Tabulation sheet.');
        }
        $data = $req->only(['exam_id', 'my_class_id', 'section_id', 'subject_id']);
        $d2 = $req->only(['exam_id', 'my_class_id', 'section_id']);
        $d = $req->only(['my_class_id', 'section_id']);
        $d['session'] = $data['year'] = $d2['year'] = $this->year;

        $students = $this->student->getRecord($d)->get();
        if($students->count() < 1){
            return back()->with('pop_error', __('msg.rnf'));
        }

        foreach ($students as $s){
            $data['student_id'] = $d2['student_id'] = $s->user_id;
            $this->exam->createMark($data);
            $older = $this->exam->latestRecord($s->user_id, $req->exam_id, $this->year);
            // Joined from another class with a result for this exam: that class is ranked without them.
            if ($this->exam->createRecord($d2)->wasRecentlyCreated && $older) {
                \App\Support\Positions::section($this->exam->find($req->exam_id), (int) $older->my_class_id, (int) $older->section_id, $this->year);
            }
        }

        return redirect()->route('marks.manage', [$req->exam_id, $req->my_class_id, $req->section_id, $req->subject_id]);
    }

    public function manage($exam_id, $class_id, $section_id, $subject_id)
    {
        if (in_array((int) $class_id, \App\Support\ReportTemplate::benchmarkClassIds(), true)) {
            return redirect()->route('marks.index')->with('flash_danger', 'This class has no marks entry. Its report is written from the Tabulation sheet.');
        }
        // HODs may open the marks of their department's subjects (to check them; they do not edit).
        $canMark = TeacherScope::canMark((int) $class_id, (int) $section_id, (int) $subject_id);
        if (!$canMark && !\App\Support\MarkApprovals::canReview($subject_id, $section_id)) {
            return redirect()->route('marks.index')->with('flash_danger', 'You can only enter marks for your own class, or for the subjects you teach.');
        }
        $d = ['exam_id' => $exam_id, 'my_class_id' => $class_id, 'section_id' => $section_id, 'subject_id' => $subject_id, 'year' => $this->year];

        $d['marks'] = $this->exam->getMark($d);
        if($d['marks']->count() < 1){
            return $this->noStudentRecord();
        }

        $d['m'] =  $d['marks']->first();
        $d['exams'] = $this->exam->all();
        $d['my_classes'] = $this->my_class->all();
        $d['sections'] = $this->my_class->getAllSections();
        $d['subjects'] = $this->my_class->getAllSubjects();
        if(Qs::userIsTeacher()){
            $d['subjects'] = $this->my_class->findSubjectByTeacher(Auth::user()->id)->where('my_class_id', $class_id);
        }
        $d['selected'] = true;
        $d['class_type'] = $ct = $this->my_class->findTypeByClass($class_id);

        return Ui::render('Marks/Manage', function () use ($d, $ct, $exam_id, $class_id, $section_id, $subject_id, $canMark) {
            $m = $d['m'];
            $exam = $m->exam;
            $tex = 'tex'.$exam->term;
            $marks = $d['marks']->load('user.student_record')->sortBy('user.name')->values();
            $locked = \App\Support\MarkApprovals::lock($exam_id, $class_id, $section_id, $subject_id, $this->year);
            $sheet = \App\Support\MarkApprovals::on() ? \App\Support\MarkApprovals::classSheet($exam_id, $class_id, $section_id, $this->year) : null;
            $notes = $sheet && $sheet->status === \App\Support\MarkApprovals::RETURNED ? (array) $sheet->returned : [];

            // Grade bands for this class type, falling back to the general bands (as MarkRepo::getGrade does).
            $grades = \App\Models\Grade::where('class_type_id', $ct->id)->get();
            $general = \App\Models\Grade::whereNull('class_type_id')->get();

            return array_merge($this->selectorProps($this->exam->getExam(['year' => $this->year]), [
                'exam_id' => (int) $exam_id, 'my_class_id' => (int) $class_id, 'section_id' => (int) $section_id, 'subject_id' => (int) $subject_id,
            ]), [
                'context' => [
                    'exam' => $exam->name,
                    'term' => $exam->term,
                    'year' => $m->year,
                    'class' => optional($m->my_class)->name,
                    'section' => optional($m->section)->name,
                    'subject' => optional($m->subject)->name,
                ],
                'grades' => $grades->map(function ($g) { return ['name' => $g->name, 'from' => (int) $g->mark_from, 'to' => (int) $g->mark_to, 'remark' => $g->remark]; })->values(),
                'generalGrades' => $general->map(function ($g) { return ['name' => $g->name, 'from' => (int) $g->mark_from, 'to' => (int) $g->mark_to, 'remark' => $g->remark]; })->values(),
                'rows' => $marks->map(function ($mk) use ($tex, $locked, $notes) {
                    return [
                        'id' => $mk->id,
                        'locked' => $locked($mk),
                        'returned' => $notes[$mk->student_id] ?? null,
                        'name' => optional($mk->user)->name,
                        'photo' => optional($mk->user)->photo,
                        'adm_no' => optional(optional($mk->user)->student_record)->adm_no,
                        'scores' => \App\Support\Assessment::scores($mk),
                        'total' => $mk->$tex,
                        'grade' => optional($mk->grade)->name,
                        'position' => $mk->sub_pos,
                    ];
                }),
                'scheme' => \App\Support\Assessment::forPage(),
                // HOD approval (switch hod_marks_approval): submitted or approved marks are locked.
                'approval' => \App\Support\MarkApprovals::forPage($exam_id, $class_id, $section_id, $subject_id, $this->year),
                'canEdit' => $canMark && $marks->contains(function ($m) use ($locked) { return !$locked($m); }),
                'urls' => array_merge($this->selectorProps(collect(), null)['urls'], [
                    'update' => route('marks.update', [$exam_id, $class_id, $section_id, $subject_id]),
                    'approval' => \App\Support\MarkApprovals::on() ? route('marks.approval', [$exam_id, $class_id, $section_id]) : null,
                    'register' => route('marks.register', [$exam_id, $class_id, $section_id, $subject_id]),
                    'history' => route('marks.history', [$exam_id, $class_id, $section_id, $subject_id]),
                    'tabulation' => Qs::userIsAcademicLead() || (\App\Support\MarkApprovals::on() && in_array((int) $section_id, TeacherScope::viewSectionIds(), true)) ? route('marks.tabulation', [$exam_id, $class_id, $section_id]) : null,
                ]),
            ]);
        }, 'pages.support_team.marks.manage', $d);
    }

    /** The subject's assessment register (the school's own layout), filled with the scores entered so far. */
    public function register($exam_id, $class_id, $section_id, $subject_id)
    {
        if (!TeacherScope::canMark((int) $class_id, (int) $section_id, (int) $subject_id) && !\App\Support\MarkApprovals::canReview($subject_id, $section_id)) {
            abort(403);
        }
        $p = ['exam_id' => $exam_id, 'my_class_id' => $class_id, 'section_id' => $section_id, 'subject_id' => $subject_id, 'year' => $this->year];
        $marks = $this->exam->getMark($p)->load('user', 'grade')->sortBy('user.name')->values();
        $exam = $this->exam->find($exam_id);
        $subject = \App\Models\Subject::with('teacher')->find($subject_id);
        $class = $this->my_class->find($class_id);
        $section = \App\Models\Section::find($section_id);
        $students = \App\Models\StudentRecord::where(['my_class_id' => $class_id, 'section_id' => $section_id, 'grad' => 0])->with('user')->get();

        return \App\Support\Pdf::loadView('pages.support_team.marks.register', [
            'scheme' => \App\Support\Assessment::scheme(), 'marks' => $marks, 'exam' => $exam, 'subject' => $subject,
            'class' => trim(optional($class)->name.' '.optional($section)->name), 'school' => Qs::getSystemName(), 'logo' => Qs::getSetting('logo'),
            'boys' => $students->filter(function ($s) { return optional($s->user)->gender === 'Male'; })->count(),
            'girls' => $students->filter(function ($s) { return optional($s->user)->gender === 'Female'; })->count(),
            'roll' => $students->count(), 'tex' => 'tex'.$exam->term,
        ])->setPaper('a4', 'landscape')->stream('Register-'.preg_replace('/[^A-Za-z0-9]+/', '-', optional($subject)->name.' '.optional($class)->name).'.pdf');
    }

    public function update(Request $req, $exam_id, $class_id, $section_id, $subject_id)
    {
        if (!TeacherScope::canMark((int) $class_id, (int) $section_id, (int) $subject_id)) {
            return Qs::json('You can only enter marks for your own class, or for the subjects you teach.', false);
        }
        $p = ['exam_id' => $exam_id, 'my_class_id' => $class_id, 'section_id' => $section_id, 'subject_id' => $subject_id, 'year' => $this->year];

        $d = $d3 = $all_st_ids = [];

        $exam = $this->exam->find($exam_id);
        $marks = $this->exam->getMark($p);
        $locked = \App\Support\MarkApprovals::lock($exam_id, $class_id, $section_id, $subject_id, $this->year);
        if ($marks->count() && $marks->every(function ($m) use ($locked) { return $locked($m); })) {
            return Qs::json('These marks are with the HOD (submitted or approved), so they cannot be changed. Ask the HOD to return them for correction.', false);
        }
        $class_type = $this->my_class->findTypeByClass($class_id);

        $mks = $req->all();

        // A mark that is not allowed stops the save, so it can never blank the pupil's other marks.
        foreach ($marks as $mk) {
            foreach (\App\Support\Assessment::scheme()['parts'] as $box) {
                $v = $mks[$box['key'].'_'.$mk->id] ?? null;
                if ($v !== null && $v !== '' && (!is_numeric($v) || $v < 0 || $v > $box['max'])) {
                    return Qs::json('Check '.optional($mk->user)->name.': '.$box['label'].' must be 0 – '.$box['max'].'. Nothing was saved.', false);
                }
            }
        }

        /** Scores, total and grade, following the school's assessment scheme (App\Support\Assessment) **/
        foreach($marks->sortBy('user.name') as $mk)
        {
            $all_st_ids[] = $mk->student_id;
            if ($locked($mk)) continue;   // submitted or approved: only returned students can be changed
            // Not on the form that was sent: the marks stay as they are.
            if (!array_filter(\App\Support\Assessment::scheme()['parts'], function ($box) use ($mks, $mk) { return array_key_exists($box['key'].'_'.$mk->id, $mks); })) continue;

            $in = [];
            foreach (\App\Support\Assessment::scheme()['parts'] as $box) {
                $in[$box['key']] = $mks[$box['key'].'_'.$mk->id] ?? null;
            }
            $before = \App\Support\Assessment::scores($mk);
            $d = \App\Support\Assessment::columns($in, (int) $exam->term);
            $total = $d['tex'.$exam->term];

         /*   if($exam->term < 3){
                $grade = $this->mark->getGrade($total, $class_type->id);
            }

            if($exam->term == 3){
                $d['cum'] = $this->mark->getSubCumTotal($total, $st_id, $subject_id, $class_id, $this->year);
                $d['cum_ave'] = $cav = $this->mark->getSubCumAvg($total, $st_id, $subject_id, $class_id, $this->year);
                $grade = $this->mark->getGrade(round($cav), $class_type->id);
            }*/
            $grade = $this->mark->getGrade($total, $class_type->id);
            $d['grade_id'] = $grade ? $grade->id : NULL;

            $this->exam->updateMark($mk->id, $d);
            $this->recordChange($mk, $before, \App\Support\Assessment::scores($mk->fresh()));
        }

        // Positions in the subject, within this section.
        \App\Support\Positions::subject($exam, (int) $class_id, (int) $section_id, (int) $subject_id, $this->year);

        /* Exam Record Update */

        unset( $p['subject_id'] );

        foreach ($all_st_ids as $st_id) {

            $p['student_id'] =$st_id;
            $d3['total'] = $this->mark->getExamTotalTerm($exam, $st_id, $class_id, $this->year);
            $d3['ave'] = $this->mark->getExamAvgTerm($exam, $st_id, $class_id, $section_id, $this->year);
            $d3['class_ave'] = $this->mark->getClassAvg($exam, $class_id, $this->year);

            $this->exam->updateRecord($p, $d3);
        }
        \App\Support\Positions::overall($exam, (int) $class_id, (int) $section_id, $this->year);
        /*Exam Record End*/

       return Qs::jsonUpdateOk();
    }

    /** Keep who changed which score, and from what to what. */
    protected function recordChange($mk, array $before, array $after): void
    {
        $labels = collect(\App\Support\Assessment::scheme()['parts'])->pluck('label', 'key');
        $changes = [];
        foreach ($after as $k => $v) {
            $old = $before[$k] ?? null;
            if ((string) ($old ?? '') === (string) ($v ?? '')) continue;
            $changes[] = ['label' => $labels[$k] ?? $k, 'from' => $old, 'to' => $v];
        }
        if (!$changes) return;
        DB::table('mark_changes')->insert(['mark_id' => $mk->id, 'student_id' => $mk->student_id, 'exam_id' => $mk->exam_id, 'my_class_id' => $mk->my_class_id,
            'section_id' => $mk->section_id, 'subject_id' => $mk->subject_id, 'user_id' => Auth::id(), 'changes' => json_encode($changes),
            'created_at' => now(), 'updated_at' => now()]);
    }

    /** Every change to this mark sheet, newest first (HODs, the academic admin, admins, and whoever enters these marks). */
    public function history($exam_id, $class_id, $section_id, $subject_id)
    {
        if (!Qs::userIsAcademicLead() && !TeacherScope::canMark((int) $class_id, (int) $section_id, (int) $subject_id) && !\App\Support\MarkApprovals::canReview($subject_id, $section_id)) {
            return Qs::json(__('msg.denied'), false);
        }
        $rows = DB::table('mark_changes as h')->leftJoin('users as s', 's.id', '=', 'h.student_id')->leftJoin('users as u', 'u.id', '=', 'h.user_id')
            ->where(['h.exam_id' => $exam_id, 'h.my_class_id' => $class_id, 'h.section_id' => $section_id, 'h.subject_id' => $subject_id])
            ->orderByDesc('h.id')->limit(500)->get(['h.id', 'h.created_at', 'h.changes', 's.name as student', 'u.name as by']);

        return response()->json(['ok' => true, 'rows' => $rows->map(function ($r) {
            return ['id' => $r->id, 'at' => (string) $r->created_at, 'student' => $r->student, 'by' => $r->by, 'changes' => json_decode($r->changes, true)];
        })]);
    }

    /** Submit to the HOD, withdraw, approve or return for correction (switch hod_marks_approval). */
    /** Submit, withdraw, approve or return the marks of a class section (or reopen one subject approved earlier). */
    public function approval(Request $req, $exam_id, $class_id, $section_id)
    {
        $subject = (int) $req->input('subject_id');
        $action = (string) $req->input('action');
        if ($subject) {
            $error = $action === 'return'
                ? \App\Support\MarkApprovals::reopenSubject((int) $exam_id, (int) $class_id, (int) $section_id, $subject, $this->year, $req->input('note'))
                : 'This step is not possible for these marks.';
        } else {
            $error = \App\Support\MarkApprovals::act($action, (int) $exam_id, (int) $class_id, (int) $section_id, $this->year, $req->input('note'), (int) $req->input('student_id'));
        }
        if ($error) {
            return Qs::json($error, false);
        }
        $done = ['submit' => 'Class submitted to the HOD.', 'withdraw' => 'Withdrawn: the marks can be corrected now.', 'approve' => 'Class approved.', 'return' => 'Returned for correction.'];

        return Qs::json($done[$action] ?? 'Done.', true);
    }

    /** Where each class's marks stand: an HOD's classes, a class teacher's own, every class for the academic leads. */
    public function approvals(Request $req)
    {
        $reviewer = Qs::userIsAcademicLead() || \App\Support\MarkApprovals::isHod();
        if (!\App\Support\MarkApprovals::on() || !($reviewer || TeacherScope::ownSectionIds())) {
            return redirect()->route('marks.index');
        }
        $rows = collect(\App\Support\MarkApprovals::overview($this->year));
        $status = in_array($req->query('status'), ['submitted', 'returned', 'draft', 'approved', 'all'], true) ? $req->query('status') : ($reviewer ? 'submitted' : 'all');

        return \Inertia\Inertia::render('Marks/Approvals', [
            'status' => $status,
            'counts' => collect(['submitted', 'returned', 'draft', 'approved'])->mapWithKeys(function ($s) use ($rows) { return [$s => $rows->where('status', $s)->count()]; })->put('all', $rows->count()),
            'rows' => $rows->filter(function ($r) use ($status) { return $status === 'all' || $r['status'] === $status; })->values(),
            'urls' => ['self' => route('marks.approvals')],
        ]);
    }

    public function comment_update(Request $req, $exr_id)
    {
        if (!$this->mayEditRecord($exr_id)) {
            return Qs::json('Only the class teacher can comment on these results.', false);
        }
        $d = Qs::userIsAcademicLead() ? $req->only(['t_comment', 'p_comment', 'conduct', 'interests']) : $req->only(['t_comment', 'conduct', 'interests']);
        foreach (['conduct', 'interests'] as $k) if (array_key_exists($k, $d)) $d[$k] = mb_substr(trim((string) $d[$k]), 0, 120) ?: null;
        foreach (['t_comment', 'p_comment'] as $k) if (array_key_exists($k, $d)) $d[$k] = mb_substr(trim((string) $d[$k]), 0, 255) ?: null;
        if ($req->has('assessments')) {
            // Only the written assessments in the design of the student's class type, each up to 1000 characters.
            $exr = \App\Models\ExamRecord::find($exr_id);
            $names = \App\Support\ReportTemplate::for(optional($this->my_class->findTypeByClass(optional($exr)->my_class_id))->id, (int) optional($exr)->my_class_id)['assessments'] ?? [];
            $in = (array) json_decode((string) $req->input('assessments'), true);
            $kept = (array) json_decode((string) optional($exr)->assessments, true);
            foreach ($names as $n) if (array_key_exists($n, $in)) $kept[$n] = mb_substr(trim((string) $in[$n]), 0, 1000);
            $d['assessments'] = json_encode(array_filter($kept, 'strlen'));
        }

        $this->exam->updateRecord(['id' => $exr_id], $d);
        return Qs::jsonUpdateOk();
    }

    public function skills_update(Request $req, $skill, $exr_id)
    {
        if (!$this->mayEditRecord($exr_id)) {
            return Qs::json('Only the class teacher can rate these skills.', false);
        }
        $d = [];
        if($skill == 'AF' || $skill == 'PS'){
            $sk = strtolower($skill);
            $d[$skill] = implode(',', $req->$sk);
        }

        $this->exam->updateRecord(['id' => $exr_id], $d);
        return Qs::jsonUpdateOk();
    }

    public function bulk($class_id = NULL, $section_id = NULL)
    {
        if ($section_id && TeacherScope::applies() && !in_array((int) $section_id, TeacherScope::viewSectionIds(), true)) {
            return redirect()->route('marks.bulk')->with('flash_danger', 'You can only open results for your own class.');
        }
        $d['my_classes'] = $this->my_class->all();
        $d['selected'] = false;

        if($class_id && $section_id){
            $d['sections'] = $this->my_class->getAllSections()->where('my_class_id', $class_id);
            $d['students'] = $st = $this->student->getRecord(['my_class_id' => $class_id, 'section_id' => $section_id])->get()->sortBy('user.name');
            if($st->count() < 1){
                return redirect()->route('marks.bulk')->with('flash_danger', __('msg.srnf'));
            }
            $d['selected'] = true;
            $d['my_class_id'] = $class_id;
            $d['section_id'] = $section_id;
        }

        return Ui::render('Marks/Tools', function () use ($d) {
            // Graphs of the class for an exam this year: the one asked for, else the latest with results.
            $results = null;
            if ($d['selected']) {
                $withResults = \App\Models\Exam::where('year', $this->year)->whereIn('id', \App\Models\ExamRecord::where('section_id', $d['section_id'])->pluck('exam_id'))->orderBy('term')->get();
                $exam = $withResults->firstWhere('id', (int) request()->query('exam')) ?: $withResults->last();
                if ($exam) {
                    $results = ['exam' => $exam->id, 'exams' => $withResults->map(function ($e) { return ['id' => $e->id, 'name' => $e->name]; })->values()]
                        + $this->classResults($exam, (int) $d['my_class_id'], (int) $d['section_id']);
                }
            }
            return array_merge($this->toolsProps('sheets', $d), [
                'results' => $results,
                'selected' => $d['selected'] ? ['class' => (int) $d['my_class_id'], 'section' => (int) $d['section_id']] : null,
                'students' => $d['selected'] ? $d['students']->map(function ($s) {
                    return ['name' => $s->user->name, 'photo' => $s->user->photo, 'adm_no' => $s->adm_no, 'url' => route('marks.year_selector', Qs::hash($s->user_id))];
                })->values() : [],
            ]);
        }, 'pages.support_team.marks.bulk', $d);
    }

    /**
     * Graphs and subject positions of one class section for one exam: each subject's average and highest score,
     * how many students got each grade, and the top three in each subject.
     */
    protected function classResults($exam, int $class_id, int $section_id): array
    {
        $tex = 'tex'.$exam->term;
        $marks = \App\Models\Mark::where(['exam_id' => $exam->id, 'my_class_id' => $class_id, 'section_id' => $section_id, 'year' => $exam->year])
            ->with(['grade', 'user', 'subject'])->get()->filter(function ($m) { return $m->subject; });
        $bySubject = $marks->groupBy('subject_id')->sortBy(function ($g) { return $g->first()->subject->name; });

        return [
            'chart' => [
                'subjects' => $bySubject->map(function ($g) use ($tex) {
                    $t = $g->pluck($tex)->filter(function ($v) { return $v !== null; });
                    return ['name' => $g->first()->subject->name, 'average' => $t->count() ? round($t->avg(), 1) : 0, 'highest' => (int) $t->max()];
                })->filter(function ($s) { return $s['highest'] > 0; })->values(),
                'grades' => $marks->filter(function ($m) { return $m->grade; })->groupBy(function ($m) { return $m->grade->name; })
                    ->map(function ($g, $name) { return ['grade' => (string) $name, 'count' => $g->count()]; })->sortBy('grade')->values(),
            ],
            'leaders' => $bySubject->map(function ($g) use ($tex) {
                $top = $g->filter(function ($m) use ($tex) { return $m->$tex !== null && $m->sub_pos; })->sortBy('sub_pos')->take(3)
                    ->map(function ($m) use ($tex) { return ['name' => optional($m->user)->name, 'score' => $m->$tex, 'pos' => (int) $m->sub_pos]; })->values();
                return ['subject' => $g->first()->subject->name, 'top' => $top];
            })->filter(function ($s) { return count($s['top']); })->values(),
        ];
    }

    /** Shared props for the marks tools page: tabulation, marksheets by class and fixing totals. */
    protected function toolsProps(string $tool, array $d): array
    {
        return [
            'tool' => $tool,
            'year' => $this->year,
            'exams' => $this->exam->getExam(['year' => $this->year])->map(function ($e) { return ['id' => $e->id, 'name' => $e->name, 'term' => (int) $e->term]; })->values(),
            'classes' => ClassOrder::sort($this->my_class->all())->filter(function ($c) {
                return !TeacherScope::applies() || \App\Models\Section::where('my_class_id', $c->id)->whereIn('id', TeacherScope::viewSectionIds())->exists();
            })->map(function ($c) { return ['id' => $c->id, 'name' => $c->name]; })->values(),
            'sections' => $this->my_class->getAllSections()->filter(function ($x) {
                return !TeacherScope::applies() || in_array((int) $x->id, TeacherScope::viewSectionIds(), true);
            })->map(function ($x) { return ['id' => $x->id, 'name' => $x->name, 'class_id' => $x->my_class_id]; })->values(),
            'selected' => null,
            'urls' => [
                'tabulation' => route('marks.tabulation'),
                'sheets' => route('marks.bulk'),
                'entry' => route('marks.index'),
            ],
        ];
    }

    /** Teachers may only comment on / rate students of the section they are class teacher of. */
    protected function mayEditRecord($exr_id): bool
    {
        if (!TeacherScope::applies()) {
            return true;
        }
        $section = \App\Models\ExamRecord::where('id', $exr_id)->value('section_id');

        return $section && in_array((int) $section, TeacherScope::ownSectionIds(), true);
    }

    public function bulk_select(Request $req)
    {
        return redirect()->route('marks.bulk', [$req->my_class_id, $req->section_id]);
    }

    public function tabulation($exam_id = NULL, $class_id = NULL, $section_id = NULL)
    {
        // Class teachers (their class) and HODs (their department) open it where report remarks are written here.
        if (!Qs::userIsAcademicLead()) {
            if (!(\App\Support\ReportTemplate::detailedOn() || \App\Support\MarkApprovals::on()) || !TeacherScope::viewSectionIds()) return redirect()->route('dashboard');
            if ($section_id && !in_array((int) $section_id, TeacherScope::viewSectionIds(), true)) return redirect()->route('marks.tabulation');
        }
        $d['my_classes'] = $this->my_class->all();
        $d['exams'] = $this->exam->getExam(['year' => $this->year]);
        $d['selected'] = FALSE;

        if($class_id && $exam_id && $section_id){

            $wh = ['my_class_id' => $class_id, 'section_id' => $section_id, 'exam_id' => $exam_id, 'year' => $this->year];

            $sub_ids = $this->mark->getSubjectIDs($wh);
            $st_ids = $this->mark->getStudentIDs($wh);
            // No marks (e.g. a benchmarks class): the pupils of the section, for their report remarks.
            if (count($st_ids) < 1 && \App\Support\ReportTemplate::detailedOn()) {
                $st_ids = \App\Models\StudentRecord::where(['section_id' => $section_id, 'grad' => 0])->pluck('user_id');
            }

            if(count($st_ids) < 1 || (count($sub_ids) < 1 && !\App\Support\ReportTemplate::detailedOn())) {
                return Qs::goWithDanger('marks.tabulation', __('msg.srnf'));
            }

            $d['subjects'] = \App\Support\ReportSubjects::filter($this->my_class->getSubjectsByIDs($sub_ids));
            $d['students'] = $this->student->getRecordByUserIDs($st_ids)->get()->sortBy('user.name');
            $d['sections'] = $this->my_class->getAllSections();

            $d['selected'] = TRUE;
            $d['my_class_id'] = $class_id;
            $d['section_id'] = $section_id;
            $d['exam_id'] = $exam_id;
            $d['year'] = $this->year;
            $d['marks'] = $mks = $this->exam->getMark($wh);
            $d['exr'] = $exr = $this->exam->getRecord($wh);

            $d['my_class'] = $mc = $this->my_class->find($class_id);
            $d['section']  = $this->my_class->findSection($section_id);
            $d['ex'] = $exam = $this->exam->find($exam_id);
            $d['tex'] = 'tex'.$exam->term;
            //$d['class_type'] = $this->my_class->findTypeByClass($mc->id);
            //$d['ct'] = $ct = $d['class_type']->code;
        }

        return Ui::render('Marks/Tools', function () use ($d) {
            $props = $this->toolsProps('tabulation', $d);
            if (!$d['selected']) return $props;
            $tex = $d['tex'];
            return array_merge($props, [
                'selected' => ['exam' => (int) $d['exam_id'], 'class' => (int) $d['my_class_id'], 'section' => (int) $d['section_id']],
                'sheet' => [
                    'title' => $d['my_class']->name.' '.$d['section']->name.' · '.$d['ex']->name.' · '.$d['year'],
                    'subjects' => $d['subjects']->map(function ($s) { return ['id' => $s->id, 'name' => $s->name, 'short' => strtoupper($s->slug ?: $s->name)]; })->values(),
                    'rows' => $d['students']->values()->map(function ($s) use ($d, $tex) {
                        $r = $d['exr']->where('student_id', $s->user_id)->first();
                        return [
                            'id' => (int) $s->user_id,
                            'name' => $s->user->name,
                            'scores' => $d['subjects']->map(function ($sub) use ($d, $s, $tex) { return optional($d['marks']->where('student_id', $s->user_id)->where('subject_id', $sub->id)->first())->$tex; })->values(),
                            'total' => optional($r)->total, 'ave' => optional($r)->ave, 'pos' => optional($r)->pos,
                            'url' => route('marks.year_selector', Qs::hash($s->user_id)),
                            'remarks' => \App\Support\ReportTemplate::detailedOn() ? route('marks.remarks.form', [(int) $d['exam_id'], Qs::hash($s->user_id)]) : null,
                        ];
                    }),
                    'print' => Qs::userIsAcademicLead() ? route('marks.print_tabulation', [$d['exam_id'], $d['my_class_id'], $d['section_id']]) : null,
                    'email' => Qs::userIsAcademicLead() || in_array((int) $d['section_id'], TeacherScope::ownSectionIds(), true) ? route('marks.email_class_reports', [$d['exam_id'], $d['my_class_id'], $d['section_id']]) : null,
                    'showPosition' => !\App\Support\School::has('subject_positions_only'),
                    'approval' => \App\Support\MarkApprovals::forClass((int) $d['exam_id'], (int) $d['my_class_id'], (int) $d['section_id'], $this->year),
                    'approvalUrl' => route('marks.approval', [$d['exam_id'], $d['my_class_id'], $d['section_id']]),
                ] + $this->classResults($d['ex'], (int) $d['my_class_id'], (int) $d['section_id']),
            ]);
        }, 'pages.support_team.marks.tabulation.index', $d);
    }

    public function print_tabulation($exam_id, $class_id, $section_id)
    {
        $wh = ['my_class_id' => $class_id, 'section_id' => $section_id, 'exam_id' => $exam_id, 'year' => $this->year];

        $sub_ids = $this->mark->getSubjectIDs($wh);
        $st_ids = $this->mark->getStudentIDs($wh);

        if(count($sub_ids) < 1 OR count($st_ids) < 1) {
            return Qs::goWithDanger('marks.tabulation', __('msg.srnf'));
        }

        $d['subjects'] = $this->my_class->getSubjectsByIDs($sub_ids);
        $d['students'] = $this->student->getRecordByUserIDs($st_ids)->get()->sortBy('user.name');

        $d['my_class_id'] = $class_id;
        $d['exam_id'] = $exam_id;
        $d['year'] = $this->year;
        $wh = ['exam_id' => $exam_id, 'my_class_id' => $class_id];
        $d['marks'] = $mks = $this->exam->getMark($wh);
        $d['exr'] = $exr = $this->exam->getRecord($wh);

        $d['my_class'] = $mc = $this->my_class->find($class_id);
        $d['section']  = $this->my_class->findSection($section_id);
        $d['ex'] = $exam = $this->exam->find($exam_id);
        $d['tex'] = 'tex'.$exam->term;
        $d['s'] = Setting::all()->flatMap(function($s){
            return [$s->type => $s->description];
        });
        //$d['class_type'] = $this->my_class->findTypeByClass($mc->id);
        //$d['ct'] = $ct = $d['class_type']->code;

        return view('pages.support_team.marks.tabulation.print', $d);
    }

    public function tabulation_select(Request $req)
    {
        return redirect()->route('marks.tabulation', [$req->exam_id, $req->my_class_id, $req->section_id]);
    }

    protected function verifyStudentExamYear($student_id, $year = null)
    {
        $years = $this->exam->getExamYears($student_id);
        $student_exists = $this->student->exists($student_id);

        if(!$year){
            if($student_exists && $years->count() > 0)
            {
                $d =['years' => $years, 'student_id' => Qs::hash($student_id)];

                return view('pages.support_team.marks.select_year', $d);
            }

            return $this->noStudentRecord();
        }

        return ($student_exists && $years->contains('year', $year)) ? true  : false;
    }

    protected function noStudentRecord()
    {
        return redirect()->route('dashboard')->with('flash_danger', __('msg.srnf'));
    }

    protected function checkPinVerified($st_id)
    {
        return Session::has('pin_verified') && Session::get('pin_verified') == $st_id;
    }

}
