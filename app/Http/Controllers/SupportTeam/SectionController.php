<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Requests\Section\SectionCreate;
use App\Http\Requests\Section\SectionUpdate;
use App\Repositories\MyClassRepo;
use App\Http\Controllers\Controller;
use App\Helpers\Ui;
use App\Support\ClassOrder;
use Illuminate\Support\Facades\DB;
use App\Repositories\UserRepo;

class SectionController extends Controller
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
        $d['sections'] = $this->my_class->getAllSections();
        $d['teachers'] = \App\User::whereIn('user_type', \App\Support\ClassTeachers::TYPES)->orderBy('name')->get();

        return Ui::render('Sections/Index', function () {
            return $this->pageProps();
        }, 'pages.support_team.sections.index', $d);
    }

    protected function pageProps($editing = null): array
    {
        $students = \App\Models\StudentRecord::inSchoolWhere(DB::table('student_records'))->groupBy('section_id')->select('section_id', DB::raw('count(*) as n'))->pluck('n', 'section_id');
        $classes = ClassOrder::sort($this->my_class->all());
        $order = $classes->pluck('id')->flip();

        return [
            'session' => Qs::getCurrentSession(),
            'canDelete' => Qs::userIsSuperAdmin(),
            'classes' => $classes->map(function ($c) { return ['id' => $c->id, 'name' => $c->name]; })->values(),
            'teachers' => \App\User::whereIn('user_type', \App\Support\ClassTeachers::TYPES)->orderBy('name')->get()->map(function ($t) { return ['id' => Qs::hash($t->id), 'name' => $t->name]; })->values(),
            'multipleTeachers' => \App\Support\ClassTeachers::multiple(),
            'sections' => $this->my_class->getAllSections()->sortBy(function ($s) use ($order) {
                return sprintf('%05d-%s', $order[$s->my_class_id] ?? 99999, $s->name);
            })->map(function ($s) use ($students) {
                return [
                    'id' => $s->id,
                    'name' => $s->name,
                    'class' => optional($s->my_class)->name,
                    'teacher' => \App\Support\ClassTeachers::names((int) $s->id),
                    'default' => (bool) $s->active,
                    'students' => (int) ($students[$s->id] ?? 0),
                    'capacity' => $s->capacity ? (int) $s->capacity : null,
                    'urls' => [
                        'edit' => route('sections.edit', $s->id),
                        'destroy' => route('sections.destroy', $s->id),
                        'students' => route('students.index', ['class' => $s->my_class_id, 'section' => $s->id]),
                    ],
                ];
            })->values(),
            'editing' => $editing,
            'urls' => ['store' => route('sections.store'), 'index' => route('sections.index')],
        ];
    }

    public function store(SectionCreate $req)
    {
        $data = $req->all();
        $data['capacity'] = $req->capacity ?: null;
        $section = $this->my_class->createSection($data);
        if (\App\Support\ClassTeachers::multiple()) {
            \App\Support\ClassTeachers::sync((int) $section->id, $this->teacherIds($req));
        }

        return Qs::jsonStoreOk();
    }

    public function edit($id)
    {
        $d['s'] = $s = $this->my_class->findSection($id);
        $d['teachers'] = \App\User::whereIn('user_type', \App\Support\ClassTeachers::TYPES)->orderBy('name')->get();

        if (is_null($s)) {
            return Qs::goWithDanger('sections.index');
        }
        return Ui::render('Sections/Index', function () use ($s) {
            return $this->pageProps([
                'name' => $s->name,
                'class' => optional($s->my_class)->name,
                'teacher_id' => $s->teacher_id ? Qs::hash($s->teacher_id) : '',
                'teacher_ids' => collect(\App\Support\ClassTeachers::idsBySection([(int) $s->id])[$s->id] ?? [])->map(function ($id) { return Qs::hash($id); })->implode(','),
                'capacity' => $s->capacity ?: '',
                'url' => route('sections.update', $s->id),
            ]);
        }, 'pages.support_team.sections.edit', $d);
    }

    public function update(SectionUpdate $req, $id)
    {
        $data = $req->only(['name', 'teacher_id', 'capacity']);
        $data['capacity'] = $req->capacity ?: null;
        $this->my_class->updateSection($id, $data);
        if (\App\Support\ClassTeachers::multiple()) {
            \App\Support\ClassTeachers::sync((int) $id, $this->teacherIds($req));
        }

        return Qs::jsonUpdateOk();
    }

    /** Class teachers sent as comma-separated hashed ids (several class teachers per section). */
    protected function teacherIds($req): array
    {
        return collect(explode(',', (string) $req->input('teacher_ids')))->map(function ($h) { return trim($h); })->filter()->map(function ($h) { return Qs::decodeHash($h); })
            ->filter(function ($id) { return \App\User::where('id', $id)->whereIn('user_type', \App\Support\ClassTeachers::TYPES)->exists(); })->values()->all();
    }

    public function destroy($id)
    {
        $section = \App\Models\Section::findOrFail($id);
        if (DB::table('student_records')->where('section_id', $section->id)->exists()) {
            return back()->with('pop_warning', 'Move the students in this section to another section first.');
        }
        if (\App\Support\Positions::hasResults('section_id', (int) $section->id)) {
            return back()->with('pop_warning', 'This section has results on record, so it cannot be deleted.');
        }
        $others = \App\Models\Section::where('my_class_id', $section->my_class_id)->where('id', '!=', $section->id)->orderBy('name');
        if (!$others->exists()) {
            return back()->with('pop_warning', 'A class needs at least one section.');
        }
        // The class's default section moves to another of its sections.
        if ($section->active) {
            $others->first()->update(['active' => 1]);
        }
        DB::transaction(function () use ($section) {
            DB::table('section_teachers')->where('section_id', $section->id)->delete();
            DB::table('subject_teachers')->where('section_id', $section->id)->delete();
            $this->my_class->deleteSection($section->id);
        });
        return back()->with('flash_success', __('msg.del_ok'));
    }

}
