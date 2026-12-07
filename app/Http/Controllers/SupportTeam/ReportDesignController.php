<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\ReportTemplate;
use App\Support\TeacherScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Report-card design per class type. The academic admin (and admins) edit it; class teachers can
 * see the design of their own class type. A live preview renders the real report sheet with a sample student.
 */
class ReportDesignController extends Controller
{
    public function __construct()
    {
        $this->middleware('teamSAT');
        // Schools with report_design_leads_only: admins, the academic admin and HODs only (not teachers).
        $this->middleware(function ($req, $next) {
            if (\App\Support\School::has('report_design_leads_only') && !Qs::userIsAcademicLead()) return redirect()->route('dashboard');
            return $next($req);
        });
    }

    /** Class types this user may see: all for admins / academic admin, their own class's type for a teacher. */
    protected function types()
    {
        $q = DB::table('class_types')->orderBy('id');
        $mine = Qs::userIsTeacher() ? DB::table('sections')->whereIn('id', TeacherScope::ownSectionIds())->pluck('my_class_id') : null;
        if ($mine !== null) {
            $q->whereIn('id', DB::table('my_classes')->whereIn('id', $mine)->pluck('class_type_id'));
        }
        $types = $q->get(['id', 'name'])->map(function ($t) { return (object) ['id' => (string) $t->id, 'name' => $t->name, 'type_id' => (int) $t->id, 'own' => null]; });

        // A design of some classes only comes right after their class type ("PRESCHOOL · RECEPTION").
        $own = ReportTemplate::ownDesigns()->filter(function ($d) use ($mine) { return $mine === null || $mine->intersect($d->class_ids)->isNotEmpty(); });

        return $types->flatMap(function ($t) use ($own) {
            return $own->filter(function ($d) use ($t) { return (int) DB::table('my_classes')->whereIn('id', $d->class_ids)->value('class_type_id') === $t->type_id; })
                ->map(function ($d) use ($t) { return (object) ['id' => 'c'.$d->id, 'name' => $t->name.' · '.$d->name, 'type_id' => $t->type_id, 'own' => $d]; })
                ->prepend($t)->values();
        })->values();
    }

    /** Classes a design is for: its own, or its class type's without those that have their own. */
    protected function classesOf($type)
    {
        $q = DB::table('my_classes')->where('class_type_id', $type->type_id)->orderBy('name');
        $type->own ? $q->whereIn('id', $type->own->class_ids) : $q->whereNotIn('id', ReportTemplate::ownDesigns()->flatMap(function ($d) { return $d->class_ids; })->all());

        return $q->get(['id', 'name']);
    }

    protected function templateOf($type): array
    {
        return $type->own ? ReportTemplate::filled($type->own->settings) : ReportTemplate::for($type->type_id);
    }

    public function index(Request $req)
    {
        $types = $this->types();
        $type = $types->firstWhere('id', (string) $req->query('type')) ?? $types->first();

        return Inertia::render('Reports/Design', [
            'types' => $types->map(function ($t) { return ['id' => $t->id, 'name' => $t->name, 'url' => route('reports.design', ['type' => $t->id])]; })->values(),
            'type' => $type ? ['id' => $type->id, 'name' => $type->name] : null,
            'template' => $type ? $this->templateOf($type) : null,
            'standard' => ReportTemplate::defaults(),
            'columns' => ReportTemplate::COLUMNS,
            'classes' => $type ? $this->classesOf($type)->map(function ($c) { return ['id' => $c->id, 'name' => $c->name]; })->values() : [],
            'defaultOptions' => \App\Support\Benchmarks::OPTIONS,
            'layouts' => ReportTemplate::detailedOn() ? ['detailed' => 'Detailed', 'benchmarks' => 'Benchmarks'] : null,
            'staff' => DB::table('users')->whereIn('user_type', ReportTemplate::headChoices())->orderBy('name')->get(['id', 'name'])->map(function ($u) { return ['id' => $u->id, 'name' => $u->name]; })->values(),
            'canEdit' => (bool) $type,   // only the class types this user may design are listed
            'urls' => $type ? ['save' => route('reports.design.save', $type->id), 'preview' => route('reports.design.preview', $type->id)] : null,
        ]);
    }

    public function save(Request $req, $type)
    {
        // Admins and the academic admin: any class type. A class teacher: the type of their own class.
        $t = $this->types()->firstWhere('id', (string) $type);
        if (!$t) {
            return Qs::json(__('msg.denied'), false);
        }
        $t->own ? ReportTemplate::saveOwn((int) $t->own->id, $this->clean($req)) : ReportTemplate::save($t->type_id, $this->clean($req));

        return Qs::json('Report card design saved for '.$t->name.'.');
    }

    /** The real report sheet for a sample student, with the design being edited (saved or not). */
    public function preview(Request $req, $type)
    {
        $t = $this->types()->firstWhere('id', (string) $type);
        abort_unless($t, 403);
        $tpl = $req->filled('template') ? $this->clean($req) : $this->templateOf($t);
        $ct = DB::table('class_types')->where('id', $t->type_id)->first();
        $class = $this->classesOf($t)->first();
        $subjects = $class ? DB::table('subjects')->where('my_class_id', $class->id)->orderBy('name')->get(['id', 'name', 'slug', 'category']) : collect();
        if ($subjects->isEmpty()) {
            $subjects = collect(['English Language', 'Mathematics', 'Integrated Science'])->map(function ($n, $i) { return (object) ['id' => $i + 1, 'name' => $n]; });
        }
        $bands = \App\Helpers\Mk::getGradeList($t->type_id)->sortByDesc('mark_from')->values();
        $gradeFor = function ($total) use ($bands) {
            $g = $bands->first(function ($b) use ($total) { return $total >= $b->mark_from && $total <= $b->mark_to; });
            return $g ? (object) ['name' => $g->name, 'remark' => $g->remark] : (object) ['name' => 'B2', 'remark' => 'Very good'];
        };
        $w = \App\Support\Assessment::scheme()['weights'] ?? null;
        $marks = $subjects->map(function ($s, $i) use ($gradeFor, $w) {
            $tca = 31 + $i % 4;
            $exm = $w ? 78 + $i % 3 : 48;
            $total = $w ? \App\Support\Assessment::weightedTotal($tca, $exm, $w) : $tca + $exm;
            return (object) ['subject_id' => $s->id, 'exam_id' => 0, 't1' => $tca - 16, 't2' => 16, 'tca' => $tca, 'exm' => $exm, 'tex1' => $total, 'grade' => $gradeFor($total), 'sub_pos' => 2 + $i];
        });
        $vals = function ($n) { return implode(',', array_map(function ($i) { return 5 - $i % 3; }, range(0, max($n - 1, 0)))); };
        $groups = collect($tpl['groups'])->keyBy('key');

        return view('pages.support_team.marks.print.index', [
            'preview' => true, 'tpl' => $tpl,
            'sr' => (object) ['user' => (object) ['name' => 'Sample Student', 'photo' => null, 'dob' => null], 'adm_no' => 'SAMPLE/001', 'house' => '', 'age' => 9],
            'my_class' => (object) ['name' => optional($class)->name ?? $ct->name], 'class_type' => $ct,
            'ex' => (object) ['id' => 0, 'term' => 1, 'year' => Qs::getCurrentSession()], 'tex' => 'tex1',
            'subjects' => $subjects, 'marks' => $marks,
            'exr' => (object) ['my_class_id' => optional($class)->id, 'total' => $marks->sum('tex1'), 'ave' => round($marks->avg('tex1'), 1), 'class_ave' => 72.4, 'pos' => 3,
                'af' => $vals(count(optional($groups['af'] ?? null)['items'] ?? [])), 'ps' => $vals(count(optional($groups['ps'] ?? null)['items'] ?? [])),
                't_comment' => 'A hardworking pupil. Keep it up.', 'p_comment' => 'Good result.', 'conduct' => 'Satisfactory', 'interests' => 'Singing and dancing',
                'benchmarks' => json_encode(collect(\App\Support\Benchmarks::statements($tpl, optional($class)->id))->values()->mapWithKeys(function ($s, $i) use ($tpl) { $o = \App\Support\Benchmarks::options($tpl); return [$s => $o[$i % count($o)]]; })),
                'assessments' => json_encode(collect($tpl['assessments'] ?? [])->mapWithKeys(function ($a) { return [$a => 'Shows good understanding and applies it in class and at home.']; }))],
            'extra' => ['on_roll' => 20, 'class_total' => round($marks->sum('tex1') * 1.04, 2), 'class_ave' => 74.87, 'teacher' => 'Class Teacher', 'promoted' => null, 'section' => 'A'],
            'nextFees' => ['set' => true, 'label' => '2nd Term '.str_replace('-', ' – ', Qs::getCurrentSession()), 'school' => 1750, 'services' => 500, 'owed' => 0, 'total' => 2250],
            'attendance' => ['days' => 60, 'present' => 57, 'late' => 2, 'absent' => 3],
            's' => Setting::all()->flatMap(function ($s) { return [$s->type => $s->description]; }),
            'year' => Qs::getCurrentSession(), 'student_id' => 0, 'exam_id' => 0,
        ]);
    }

    /** Validate and tidy a design sent from the page. */
    protected function clean(Request $req): array
    {
        $t = json_decode((string) $req->input('template'), true);
        abort_unless(is_array($t), 422);
        $lines = function ($v, $max = 30) {
            return array_values(array_slice(array_filter(array_map(function ($x) { return mb_substr(trim((string) $x), 0, 80); }, (array) $v), 'strlen'), 0, $max));
        };
        $text = function ($v, $max = 80) { return mb_substr(trim((string) $v), 0, $max); };
        $base = ReportTemplate::defaults();

        return [
            'title' => $text($t['title'] ?? $base['title']) ?: 'REPORT SHEET',
            'layout' => ReportTemplate::detailedOn() && in_array($t['layout'] ?? '', ['detailed', 'benchmarks'], true) ? $t['layout'] : 'standard',
            'benchmarks' => collect((array) ($t['benchmarks'] ?? []))->filter(function ($v, $k) { return ($k === 'all' || ctype_digit((string) $k)) && trim((string) $v) !== ''; })
                ->map(function ($v) { return mb_substr((string) $v, 0, 8000); })->all(),
            'benchmark_options' => $lines($t['benchmark_options'] ?? [], 30),
            'conduct_options' => array_values(array_slice(array_filter(array_map(function ($x) { return mb_substr(trim((string) $x), 0, 120); }, (array) ($t['conduct_options'] ?? [])), 'strlen'), 0, 40)),
            'interest_options' => array_values(array_slice(array_filter(array_map(function ($x) { return mb_substr(trim((string) $x), 0, 120); }, (array) ($t['interest_options'] ?? [])), 'strlen'), 0, 40)),
            'remark_options' => mb_substr((string) ($t['remark_options'] ?? ''), 0, 8000),
            'head_id' => !empty($t['head_id']) && DB::table('users')->where('id', (int) $t['head_id'])->whereIn('user_type', ReportTemplate::headChoices())->exists() ? (int) $t['head_id'] : null,
            'columns' => collect($t['columns'] ?? [])->filter(function ($c) { return isset(ReportTemplate::COLUMNS[$c['key'] ?? '']); })
                ->map(function ($c) use ($text) { return ['key' => $c['key'], 'label' => $text($c['label'] ?? '', 40) ?: ReportTemplate::COLUMNS[$c['key']], 'show' => !empty($c['show'])]; })->values()->all(),
            'summary' => !empty($t['summary']),
            'groups' => collect(['af', 'ps'])->map(function ($k) use ($t, $text, $lines, $base) {
                $g = collect($t['groups'] ?? [])->firstWhere('key', $k) ?? collect($base['groups'])->firstWhere('key', $k);
                return ['key' => $k, 'title' => $text($g['title'] ?? '', 40) ?: strtoupper($k), 'show' => !empty($g['show']), 'items' => $lines($g['items'] ?? [])];
            })->all(),
            'key' => ['show' => !empty($t['key']['show']), 'scale' => $lines($t['key']['scale'] ?? [], 10)],
            'grading' => !empty($t['grading']),
            'attendance' => !empty($t['attendance']),
            'comments' => [
                'conduct' => !empty($t['comments']['conduct']), 'conduct_label' => $text($t['comments']['conduct_label'] ?? '', 60) ?: $base['comments']['conduct_label'],
                'interests' => !empty($t['comments']['interests']), 'interests_label' => $text($t['comments']['interests_label'] ?? '', 60) ?: $base['comments']['interests_label'],
                'teacher' => !empty($t['comments']['teacher']), 'teacher_label' => $text($t['comments']['teacher_label'] ?? '', 60) ?: $base['comments']['teacher_label'],
                'head' => !empty($t['comments']['head']), 'head_label' => $text($t['comments']['head_label'] ?? '', 60) ?: $base['comments']['head_label'],
                'next_term_begins' => !empty($t['comments']['next_term_begins']), 'next_term_fees' => !empty($t['comments']['next_term_fees']),
            ],
            'signatures' => $lines($t['signatures'] ?? [], 4),
            'assessments' => $lines($t['assessments'] ?? [], 5),
            'footer' => $text($t['footer'] ?? '', 200),
        ];
    }
}
