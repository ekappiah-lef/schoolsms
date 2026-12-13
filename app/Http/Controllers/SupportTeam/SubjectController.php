<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Requests\Subject\SubjectCreate;
use App\Http\Requests\Subject\SubjectUpdate;
use App\Repositories\MyClassRepo;
use App\Repositories\UserRepo;
use App\Http\Controllers\Controller;
use App\Helpers\Ui;
use App\Support\ClassOrder;

class SubjectController extends Controller
{
    protected $my_class, $user;

    public function __construct(MyClassRepo $my_class, UserRepo $user)
    {
        $this->middleware('classesAccess', ['except' => ['destroy',] ]);
        $this->middleware('super_admin', ['only' => ['destroy',] ]);

        $this->my_class = $my_class;
        $this->user = $user;
    }

    public function index()
    {
        $d['my_classes'] = $this->my_class->all();
        $d['teachers'] = \App\User::whereIn('user_type', \App\Support\ClassTeachers::TYPES)->orderBy('name')->get();
        $d['subjects'] = $this->my_class->getAllSubjects();

        return Ui::render('Subjects/Index', function () {
            return $this->pageProps();
        }, 'pages.support_team.subjects.index', $d);
    }

    protected function pageProps($editing = null): array
    {
        $classes = ClassOrder::sort($this->my_class->all());
        $order = $classes->pluck('id')->flip();

        return [
            'session' => Qs::getCurrentSession(),
            'canDelete' => Qs::userIsSuperAdmin(),
            'showCategory' => \App\Support\School::has('core_elective_subjects'),
            'showOnReport' => \App\Support\ReportSubjects::on(),
            'perSection' => \App\Support\SubjectTeachers::on(),
            'classes' => $classes->map(function ($c) { return ['id' => $c->id, 'name' => $c->name]; })->values(),
            'teachers' => \App\User::whereIn('user_type', \App\Support\ClassTeachers::TYPES)->orderBy('name')->get()->map(function ($t) { return ['id' => Qs::hash($t->id), 'name' => $t->name]; })->values(),
            'subjects' => $this->my_class->getAllSubjects()->sortBy(function ($s) use ($order) {
                return sprintf('%05d-%s', $order[$s->my_class_id] ?? 99999, $s->name);
            })->map(function ($s) {
                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'slug' => $s->slug,
                    'category' => $s->category ?: 'core',
                    'on_report' => $s->on_report === null ? true : (bool) $s->on_report,
                    'class' => optional($s->my_class)->name,
                    'teacher' => collect([optional($s->teacher)->name, \App\Support\SubjectTeachers::label((int) $s->id)])->filter()->implode('; ') ?: null,
                    'urls' => ['edit' => route('subjects.edit', $s->id), 'destroy' => route('subjects.destroy', $s->id)],
                ];
            })->values(),
            'editing' => $editing,
            'urls' => ['store' => route('subjects.store'), 'index' => route('subjects.index')],
        ];
    }

    public function store(SubjectCreate $req)
    {
        $data = $req->all();
        $this->my_class->createSubject($data);

        return Qs::jsonStoreOk();
    }

    public function edit($id)
    {
        $d['s'] = $sub = $this->my_class->findSubject($id);
        $d['my_classes'] = $this->my_class->all();
        $d['teachers'] = \App\User::whereIn('user_type', \App\Support\ClassTeachers::TYPES)->orderBy('name')->get();

        if (is_null($sub)) {
            return Qs::goWithDanger('subjects.index');
        }
        return Ui::render('Subjects/Index', function () use ($sub) {
            return $this->pageProps([
                'name' => $sub->name,
                'slug' => $sub->slug,
                'category' => $sub->category ?: 'core',
                'on_report' => $sub->on_report === null || $sub->on_report ? '1' : '0',
                'my_class_id' => (string) $sub->my_class_id,
                'teacher_id' => $sub->teacher_id ? Qs::hash($sub->teacher_id) : '',
                'url' => route('subjects.update', $sub->id),
                // Per-section teachers: every section of the class with its teachers (hashed ids).
                'sections' => \App\Models\Section::where('my_class_id', $sub->my_class_id)->orderBy('name')->get(['id', 'name'])->map(function ($s) { return ['id' => $s->id, 'name' => $s->name]; })->values(),
                'section_teachers' => json_encode(collect(\App\Support\SubjectTeachers::bySection((int) $sub->id))->map(function ($ids) { return array_map(function ($i) { return Qs::hash($i); }, $ids); })),
            ]);
        }, 'pages.support_team.subjects.edit', $d);
    }

    public function update(SubjectUpdate $req, $id)
    {
        $data = $req->except('section_teachers');
        $this->my_class->updateSubject($id, $data);
        if (\App\Support\SubjectTeachers::on() && $req->has('section_teachers')) {
            $map = collect((array) json_decode((string) $req->input('section_teachers'), true))->map(function ($ids) {
                return collect((array) $ids)->map(function ($h) { return (int) Qs::decodeHash($h); })
                    ->filter(function ($id) { return \App\User::where('id', $id)->whereIn('user_type', \App\Support\ClassTeachers::TYPES)->exists(); })->values()->all();
            })->all();
            \App\Support\SubjectTeachers::sync((int) $id, $map);
        }

        return Qs::jsonUpdateOk();
    }

    public function destroy($id)
    {
        if (\App\Support\Positions::hasResults('subject_id', (int) $id)) {
            return back()->with('flash_danger', 'This subject has marks on record, so it cannot be deleted.');
        }
        $this->my_class->deleteSubject($id);
        return back()->with('flash_success', __('msg.del_ok'));
    }
}
