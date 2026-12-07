<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Requests\TimeTable\TSRequest;
use App\Http\Requests\TimeTable\TTRecordRequest;
use App\Http\Requests\TimeTable\TTRequest;
use App\Models\Setting;
use App\Repositories\ExamRepo;
use App\Repositories\MyClassRepo;
use App\Repositories\TimeTableRepo;
use App\Http\Controllers\Controller;
use App\Helpers\Ui;
use App\Support\ClassOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TimeTableController extends Controller
{
    protected $tt, $my_class, $exam, $year;

    public function __construct(TimeTableRepo $tt, MyClassRepo $mc, ExamRepo $exam)
    {
        $this->tt = $tt;
        $this->my_class = $mc;
        $this->exam = $exam;
        $this->year = Qs::getCurrentSession();

        // Schools with timetables_staff_only: not for parents and students.
        $this->middleware(function ($req, $next) {
            return self::hiddenFromUser() ? redirect()->route('dashboard')->with('pop_error', __('msg.denied')) : $next($req);
        });

        // A department head builds the timetables of their department's classes only.
        $this->middleware(function ($req, $next) {
            $ids = self::editableClassIds();
            if ($ids === null) return $next($req);
            $classes = [];
            $ttrOf = function ($id) { return \App\Models\TimeTableRecord::where('id', (int) $id)->value('my_class_id'); };
            if ($req->route('ttr')) $classes[] = $ttrOf($req->route('ttr'));
            if ($req->route('tt')) $classes[] = $ttrOf(\App\Models\TimeTable::where('id', (int) $req->route('tt'))->value('ttr_id'));
            if ($req->route('ts')) $classes[] = $ttrOf(\App\Models\TimeSlot::where('id', (int) $req->route('ts'))->value('ttr_id'));
            if ($req->filled('ttr_id') && !$req->routeIs('ts.use')) $classes[] = $ttrOf($req->input('ttr_id'));
            if ($req->filled('my_class_id')) $classes[] = $req->input('my_class_id');
            foreach ($classes as $c) {
                if (!in_array((int) $c, $ids, true)) {
                    $msg = 'You can only build timetables for the classes in your department.';
                    return $req->expectsJson() || $req->ajax() ? Qs::json($msg, false) : redirect()->route('tt.index')->with('flash_danger', $msg);
                }
            }
            return $next($req);
        })->only(['manage', 'store_record', 'edit_record', 'update_record', 'store', 'update', 'delete', 'store_time_slot', 'use_time_slot', 'edit_time_slot', 'delete_time_slot', 'update_time_slot']);
    }

    /** Timetables are kept from this user (a parent or student where timetables_staff_only is on). */
    public static function hiddenFromUser(): bool
    {
        return (Qs::userIsParent() || Qs::userIsStudent()) && \App\Support\School::has('timetables_staff_only');
    }

    /** Classes whose timetables the user may build: null for the academic leads (all), a department head's department classes. */
    public static function editableClassIds(): ?array
    {
        if (Qs::userIsAcademicLead()) return null;
        $types = \App\Support\TeacherScope::isDepartmentHead() ? \App\Support\TeacherScope::headedClassTypeIds() : [];

        return \App\Models\MyClass::whereIn('class_type_id', $types)->pluck('id')->map(function ($v) { return (int) $v; })->all();
    }

    /**
     * Classes whose timetables the user may see: students their own class, parents their children's,
     * teachers the classes they are class teacher of or teach a subject in; admins null (all).
     */
    protected function visibleClassIds(): ?array
    {
        if (Qs::userIsTeacher()) {
            // A department head also sees the timetables of their department's classes.
            $dept = \App\Models\Section::whereIn('id', \App\Support\TeacherScope::viewSectionIds())->pluck('my_class_id')->map(function ($v) { return (int) $v; })->all();
            return array_values(array_unique(array_merge(\App\Support\TeacherScope::markClassIds(), $dept)));
        }
        if (Qs::userIsStudent()) {
            return DB::table('student_records')->where('user_id', Auth::id())->pluck('my_class_id')->all();
        }
        if (Qs::userIsParent()) {
            return DB::table('student_records')->where('my_parent_id', Auth::id())->where('grad', 0)->pluck('my_class_id')->unique()->values()->all();
        }

        return null;
    }

    protected function canSee($ttr): bool
    {
        $ids = $this->visibleClassIds();

        return $ids === null || in_array((int) $ttr->my_class_id, array_map('intval', $ids), true);
    }

    public function index()
    {
        $d['exams'] = $this->exam->getExam(['year' => $this->year]);
        $d['my_classes'] = $this->my_class->all();
        $d['tt_records'] = $this->tt->getAllRecords();

        $ids = $this->visibleClassIds();
        if ($ids !== null) {
            $mine = $d['tt_records']->filter(function ($r) use ($ids) { return in_array((int) $r->my_class_id, array_map('intval', $ids), true) && $r->year === $this->year; })->values();
            $classTimetables = $mine->whereNull('exam_id')->values();
            // A student (or a parent with one child) opens straight on the class timetable.
            if ($classTimetables->count() === 1 && $mine->count() === 1) {
                return redirect()->route('ttr.show', $classTimetables->first()->id);
            }
            $d['tt_records'] = $mine;
        }

        return Ui::render('Timetables/Index', function () use ($d) {
            return $this->pageProps($d['tt_records']);
        }, 'pages.support_team.timetables.index', $d);
    }

    protected function pageProps($records, $editing = null): array
    {
        $periods = DB::table('time_tables')->groupBy('ttr_id')->select('ttr_id', DB::raw('count(*) as n'))->pluck('n', 'ttr_id');
        $slots = DB::table('time_slots')->groupBy('ttr_id')->select('ttr_id', DB::raw('count(*) as n'))->pluck('n', 'ttr_id');
        $isSA = Qs::userIsAcademicLead();
        $editable = self::editableClassIds();
        $canEdit = function ($classId) use ($editable) { return $editable === null || in_array((int) $classId, $editable, true); };
        $classes = ClassOrder::sort($this->my_class->all()->load('class_type'));

        // A parent sees which of their children each timetable is for.
        $childrenOf = Qs::userIsParent()
            ? DB::table('student_records as sr')->join('users as u', 'u.id', '=', 'sr.user_id')->where('sr.my_parent_id', Auth::id())->where('sr.grad', 0)
                ->orderBy('u.name')->get(['u.name', 'sr.my_class_id'])->groupBy('my_class_id')->map(function ($g) { return $g->pluck('name')->values(); })
            : collect();

        $rows = $records->sortByDesc('year')->map(function ($r) use ($periods, $slots, $isSA, $childrenOf, $canEdit) {
            $edits = $isSA || (!Qs::userIsParent() && !Qs::userIsStudent() && $canEdit($r->my_class_id));
            return [
                'id' => $r->id,
                'name' => $r->name,
                'class' => optional($r->my_class)->name,
                'children' => $childrenOf[$r->my_class_id] ?? [],
                'type' => $r->exam_id ? 'exam' : 'class',
                'exam' => optional($r->exam)->name,
                'year' => $r->year,
                'periods' => (int) ($periods[$r->id] ?? 0),
                'slots' => (int) ($slots[$r->id] ?? 0),
                'updated' => optional($r->updated_at)->toIso8601String(),
                'urls' => array_filter([
                    'show' => route('ttr.show', $r->id),
                    'print' => route('ttr.print', $r->id),
                    'manage' => $edits ? route('ttr.manage', $r->id) : null,
                    'edit' => $edits ? route('ttr.edit', $r->id) : null,
                    'destroy' => Qs::userIsSuperAdmin() ? route('ttr.destroy', $r->id) : null,
                ]),
            ];
        })->values();

        $current = $rows->where('year', $this->year);

        return [
            'session' => $this->year,
            'canCreate' => $isSA || ($editable !== null && count($editable) > 0),
            // staff | student | parent: parents and students only see their own classes, to view and print.
            'viewer' => Qs::userIsParent() ? 'parent' : (Qs::userIsStudent() ? 'student' : 'staff'),
            'records' => $rows,
            'summary' => [
                'periods' => (int) $current->sum('periods'),
                'classesCovered' => $current->pluck('class')->filter()->unique()->count(),
                'classes' => $classes->count(),
                'updated' => $rows->max('updated'),
            ],
            // Class options grouped by class type, like the design's <optgroup>s.
            'classGroups' => $classes->filter(function ($c) use ($canEdit) { return $canEdit($c->id); })->groupBy(function ($c) { return optional($c->class_type)->name ?? 'Other'; })->map(function ($g, $type) {
                return ['label' => $type, 'options' => $g->map(function ($c) { return ['id' => $c->id, 'name' => $c->name]; })->values()];
            })->values(),
            'exams' => $this->exam->getExam(['year' => $this->year])->map(function ($e) { return ['id' => $e->id, 'name' => $e->name, 'term' => $e->term]; })->values(),
            'editing' => $editing,
            'urls' => ['store' => route('ttr.store'), 'index' => route('tt.index')],
        ];
    }

    public function manage($ttr_id)
    {
        $d['ttr_id'] = $ttr_id;
        $d['ttr'] = $ttr = $this->tt->findRecord($ttr_id);
        $d['time_slots'] = $this->tt->getTimeSlotByTTR($ttr_id);
        $d['ts_existing'] = $this->tt->getExistingTS($ttr_id);
        $d['subjects'] = $this->my_class->getSubject(['my_class_id' => $ttr->my_class_id])->get();
        $d['my_class'] = $this->my_class->find($ttr->my_class_id);

        if($ttr->exam_id){
            $d['exam_id'] = $ttr->exam_id;
            $d['exam'] = $this->exam->find($ttr->exam_id);
        }

        $d['tts'] = $this->tt->getTimeTable(['ttr_id' => $ttr_id]);

        return Ui::render('Timetables/Manage', function () use ($ttr_id) { return $this->manageProps($ttr_id); }, 'pages.support_team.timetables.manage', $d);
    }

    /** Timetable builder: time slots, and the subject in each slot for each day (or exam date). */
    protected function manageProps($ttr_id, $editSlot = null): array
    {
        $ttr = $this->tt->findRecord($ttr_id);
        $isExam = (bool) $ttr->exam_id;
        $slots = $this->tt->getTimeSlotByTTR($ttr_id)->sortBy('timestamp_from')->values();
        $tts = $this->tt->getTimeTable(['ttr_id' => $ttr_id]);
        $parse = function ($t) {
            return preg_match('/^(\d{1,2}):(\d{2})\s*(AM|PM)$/i', trim((string) $t), $m) ? ['hour' => (string) (int) $m[1], 'min' => $m[2], 'meridian' => strtoupper($m[3])] : ['hour' => '', 'min' => '', 'meridian' => ''];
        };

        return [
            'record' => [
                'id' => $ttr->id, 'name' => $ttr->name, 'year' => $ttr->year, 'class' => optional($this->my_class->find($ttr->my_class_id))->name,
                'exam' => $isExam ? optional($this->exam->find($ttr->exam_id))->name : null,
            ],
            'isExam' => $isExam,
            'days' => $isExam ? $tts->pluck('exam_date')->filter()->unique()->sort()->values() : Qs::getDaysOfTheWeek(),
            'slots' => $slots->map(function ($t) use ($parse) {
                return ['id' => $t->id, 'full' => $t->full, 'label' => $t->label, 'days' => $t->days ?: [], 'names' => (object) ($t->day_names ?: []), 'from' => $parse($t->time_from), 'to' => $parse($t->time_to),
                    'urls' => ['update' => route('ts.update', $t->id), 'destroy' => route('ts.destroy', $t->id)]];
            })->values(),
            'entries' => $tts->map(function ($e) {
                return ['id' => $e->id, 'ts_id' => $e->ts_id, 'day' => $e->day, 'exam_date' => $e->exam_date, 'subject_id' => $e->subject_id, 'subject' => optional($e->subject)->name,
                    'urls' => ['update' => route('tt.update', $e->id), 'destroy' => route('tt.delete', $e->id)]];
            })->values(),
            'breakNames' => \App\Support\Lists::get('break_names'),
            'subjects' => $this->my_class->getsubject(['my_class_id' => $ttr->my_class_id])->get()->map(function ($x) { return ['id' => $x->id, 'name' => $x->name]; })->values(),
            'others' => $this->tt->getExistingTS($ttr_id)->map(function ($r) { return ['id' => $r->id, 'name' => $r->name]; })->values(),
            'canDelete' => Qs::userIsSuperAdmin(),
            'editSlot' => $editSlot,
            'urls' => [
                'index' => route('tt.index'), 'edit' => route('ttr.edit', $ttr->id), 'show' => route('ttr.show', $ttr->id), 'print' => route('ttr.print', $ttr->id),
                'storeSlot' => route('ts.store'), 'useSlots' => route('ts.use', $ttr->id), 'storeEntry' => route('tt.store'),
            ],
        ];
    }

    public function store(TTRequest $req)
    {
        $data = $req->all();
        $tms = $this->tt->findTimeSlot($req->ts_id);
        if (!self::slotFree($tms, $req->day ?: null) && !$req->exam_date) {
            return Qs::json($tms->nameOn($req->day).' takes this time on '.$req->day.'.', false);
        }
        $d_date = $req->exam_date ?? $req->day;
        $data['timestamp_from'] = strtotime($d_date.' '.$tms->time_from);
        $data['timestamp_to'] = strtotime($d_date.' '.$tms->time_to);

        $this->tt->create($data);

        return Qs::jsonStoreOk();
    }

    public function update(TTRequest $req, $tt_id)
    {
        $data = $req->all();
        $tms = $this->tt->findTimeSlot($req->ts_id);
        $d_date = $req->exam_date ?? $req->day;
        $data['timestamp_from'] = strtotime($d_date.' '.$tms->time_from);
        $data['timestamp_to'] = strtotime($d_date.' '.$tms->time_to);

        $this->tt->update($tt_id, $data);

        return back()->with('flash_success', __('msg.update_ok'));

    }

    public function delete($tt_id)
    {
        $this->tt->delete($tt_id);
        return back()->with('flash_success', __('msg.delete_ok'));
    }

    /*********** TIME SLOTS *************/

    public function store_time_slot(TSRequest $req)
    {
        $data = $req->all();
        $data['time_from'] = $tf =$req->hour_from.':'.$req->min_from.' '.$req->meridian_from;
        $data['time_to'] = $tt = $req->hour_to.':'.$req->min_to.' '.$req->meridian_to;
        $data['timestamp_from'] = strtotime('2000-01-01 '.$tf);   // the time of day only, so slots sort by the clock
        $data['timestamp_to'] = strtotime('2000-01-01 '.$tt);
        $data['full'] = $tf.' - '.$tt;
        [$data['label'], $data['days'], $data['day_names']] = self::slotNames($req);

        if($tf == $tt){
            return response()->json(['msg' => __('msg.invalid_time_slot'), 'ok' => FALSE]);
        }

        $this->tt->createTimeSlot($data);
        return Qs::jsonStoreOk();
    }

    /** [name, days, the activity on each day] of a slot: a lesson period, a break, or held on some days only. */
    protected static function slotNames($req): array
    {
        $days = self::slotDays($req->input('days'));
        \App\Support\Lists::add('break_names', $req->label);   // a new name is offered next time
        if (!$days) return [trim((string) $req->label) ?: null, null, null];
        $in = (array) json_decode((string) $req->input('day_names'), true);
        $names = [];
        foreach ($days as $d) {
            $v = mb_substr(trim((string) ($in[$d] ?? '')), 0, 40);
            if ($v !== '') { $names[$d] = $v; \App\Support\Lists::add('break_names', $v); }
        }
        $label = trim((string) $req->label) ?: (reset($names) ?: null);

        return [$label, $label ? $days : null, $label && $names ? $names : null];
    }

    /** The days a labelled slot is held on (none: every day, i.e. a break). */
    protected static function slotDays($days): ?array
    {
        $days = is_array($days) ? $days : array_filter(array_map('trim', explode(',', (string) $days)));
        $days = array_values(array_intersect(Qs::getDaysOfTheWeek(), $days));

        return $days ?: null;
    }

    /** May a subject go into this slot on this day? Not into a break, nor on the days of a some-days slot. */
    protected static function slotFree($ts, ?string $day): bool
    {
        if (!$ts->label) return true;

        return $ts->days && $day && !in_array($day, $ts->days, true);
    }

    public function use_time_slot(Request $req, $ttr_id)
    {
        $this->validate($req, ['ttr_id' => 'required'], [], ['ttr_id' => 'TimeTable Record']);

        $d = [];  //  Empty Current Time Slot Before Adding New
        $this->tt->deleteTimeSlots(['ttr_id' => $ttr_id]);
        $time_slots = $this->tt->getTimeSlotByTTR($req->ttr_id)->toArray();

        foreach($time_slots as $ts){
            $ts['ttr_id'] = $ttr_id;
            $this->tt->createTimeSlot($ts);
        }

        return redirect()->route('ttr.manage', $ttr_id)->with('flash_success', __('msg.update_ok'));

    }

    public function edit_time_slot($ts_id)
    {
        $d['tms'] = $tms = $this->tt->findTimeSlot($ts_id);

        return Ui::render('Timetables/Manage', function () use ($tms) { return $this->manageProps($tms->ttr_id, (int) $tms->id); }, 'pages.support_team.timetables.time_slots.edit', $d);
    }

    public function update_time_slot(TSRequest $req, $ts_id)
    {
        $data = $req->all();
        $data['time_from'] = $tf =$req->hour_from.':'.$req->min_from.' '.$req->meridian_from;
        $data['time_to'] = $tt = $req->hour_to.':'.$req->min_to.' '.$req->meridian_to;
        $data['timestamp_from'] = strtotime('2000-01-01 '.$tf);   // the time of day only, so slots sort by the clock
        $data['timestamp_to'] = strtotime('2000-01-01 '.$tt);
        $data['full'] = $tf.' - '.$tt;
        [$data['label'], $data['days'], $data['day_names']] = self::slotNames($req);

        if($tf == $tt){
            return back()->with('flash_danger', __('msg.invalid_time_slot'));
        }

        $this->tt->updateTimeSlot($ts_id, $data);
        return redirect()->route('ttr.manage', $req->ttr_id)->with('flash_success', __('msg.update_ok'));
    }

    public function delete_time_slot($ts_id)
    {
        $this->tt->deleteTimeSlot($ts_id);
        return back()->with('flash_success', __('msg.delete_ok'));
    }


    /*********** RECORDS *************/

    public function edit_record($ttr_id)
    {
        $d['ttr'] = $ttr = $this->tt->findRecord($ttr_id);
        $d['exams'] = $this->exam->getExam(['year' => $ttr->year]);
        $d['my_classes'] = $this->my_class->all();

        return Ui::render('Timetables/Index', function () use ($ttr) {
            return $this->pageProps($this->tt->getAllRecords(), [
                'name' => $ttr->name,
                'my_class_id' => (string) $ttr->my_class_id,
                'exam_id' => $ttr->exam_id ? (string) $ttr->exam_id : '',
                'year' => $ttr->year,
                'url' => route('ttr.update', $ttr->id),
                'manage' => route('ttr.manage', $ttr->id),
            ]);
        }, 'pages.support_team.timetables.edit', $d);
    }

    /**
     * The timetable as a grid, the way schools print it: days down the side, periods across.
     * A labelled slot (Break, Registration …) is one tall cell across every day; the same subject in
     * periods next to each other on a day is merged into one wide cell.
     */
    protected function grid($ttr): array
    {
        $slots = $this->tt->getTimeSlotByTTR($ttr->id)->sortBy('timestamp_from')->values();
        $tts = $this->tt->getTimeTable(['ttr_id' => $ttr->id]);
        $isExam = (bool) $ttr->exam_id;
        $key = $isExam ? 'exam_date' : 'day';
        if ($isExam) {
            $days = $tts->pluck('exam_date')->filter()->unique()->sort()->values()->all();
        } else {
            $used = $tts->pluck('day')->unique()->all();
            $days = array_values(array_filter(Qs::getDaysOfTheWeek(), function ($d) use ($used) { return !in_array($d, ['Saturday', 'Sunday'], true) || in_array($d, $used, true); }));
        }
        // One colour per subject, in the order the subjects first appear.
        $colours = $tts->sortBy('ts_id')->pluck('subject_id')->filter()->unique()->values()->flip()->all();

        $rows = [];
        foreach ($days as $i => $day) {
            $cells = [];
            foreach ($slots as $ts) {
                if ($ts->label && !$ts->days) {
                    if ($i === 0) $cells[] = ['kind' => 'break', 'text' => $ts->label, 'colspan' => 1, 'rowspan' => count($days)];
                    if ($cells) $cells[count($cells) - 1]['open'] = false; // never merge across a break
                    continue;
                }
                // Held on some days only (Assembly on Monday …): its own cell on those days, a period on the others.
                if ($ts->label && in_array($day, $ts->days, true)) {
                    if ($cells) $cells[count($cells) - 1]['open'] = false;
                    $cells[] = ['kind' => 'activity', 'text' => $ts->nameOn($day), 'colspan' => 1, 'rowspan' => 1, 'open' => false];
                    continue;
                }
                $e = $tts->where('ts_id', $ts->id)->where($key, $day)->first();
                $name = $e ? optional($e->subject)->name : null;
                $last = count($cells) - 1;
                if ($name && $last >= 0 && ($cells[$last]['open'] ?? false) && $cells[$last]['kind'] === 'subject' && $cells[$last]['text'] === $name) {
                    $cells[$last]['colspan']++;
                    continue;
                }
                $cells[] = ['kind' => $name ? 'subject' : 'empty', 'text' => $name, 'colspan' => 1, 'rowspan' => 1, 'open' => true,
                    'colour' => $e ? ($colours[$e->subject_id] ?? 0) : null];
            }
            $rows[] = ['day' => $day, 'cells' => array_map(function ($c) { unset($c['open']); return $c; }, $cells)];
        }

        // One day at a time (phones): each slot in order with what is on.
        $byDay = [];
        foreach ($days as $day) {
            $list = [];
            foreach ($slots as $ts) {
                if ($ts->label && (!$ts->days || in_array($day, $ts->days, true))) {
                    $list[] = ['from' => $ts->time_from, 'to' => $ts->time_to, 'kind' => $ts->days ? 'activity' : 'break', 'text' => $ts->nameOn($day)];
                    continue;
                }
                $e = $tts->where('ts_id', $ts->id)->where($key, $day)->first();
                $name = $e ? optional($e->subject)->name : null;
                $list[] = ['from' => $ts->time_from, 'to' => $ts->time_to, 'kind' => $name ? 'subject' : 'empty', 'text' => $name, 'colour' => $e ? ($colours[$e->subject_id] ?? 0) : null];
            }
            $byDay[] = ['day' => $day, 'periods' => $list];
        }

        return [
            'isExam' => $isExam,
            'slots' => $slots->map(function ($t) { return ['id' => $t->id, 'from' => $t->time_from, 'to' => $t->time_to, 'label' => $t->days ? null : $t->label]; })->values()->all(),
            'rows' => $rows,
            'byDay' => $byDay,
        ];
    }

    public function show_record($ttr_id)
    {
        $ttr = $this->tt->findRecord($ttr_id);
        if (!$ttr || !$this->canSee($ttr)) {
            return redirect()->route('tt.index')->with('flash_danger', 'You can only see your own class timetable.');
        }
        $class = $this->my_class->find($ttr->my_class_id);
        $exam = $ttr->exam_id ? $this->exam->find($ttr->exam_id) : null;
        $grid = $this->grid($ttr);
        // Other timetables this user may open (e.g. the exam timetable of the same class).
        $ids = $this->visibleClassIds();
        $others = $this->tt->getAllRecords()->filter(function ($r) use ($ttr, $ids) {
            return $r->id !== $ttr->id && $r->year === $ttr->year && ($ids === null ? $r->my_class_id == $ttr->my_class_id : in_array((int) $r->my_class_id, array_map('intval', $ids), true));
        })->map(function ($r) { return ['name' => $r->name, 'url' => route('ttr.show', $r->id)]; })->values();

        return Ui::render('Timetables/Show', function () use ($ttr, $class, $exam, $grid, $others) {
            return $grid + [
                'record' => ['name' => $ttr->name, 'year' => $ttr->year, 'class' => optional($class)->name, 'exam' => optional($exam)->name],
                'others' => $others,
                'urls' => array_filter([
                    'print' => route('ttr.print', $ttr->id),
                    'manage' => (Qs::userIsAcademicLead() || (($e = self::editableClassIds()) && in_array((int) $ttr->my_class_id, $e, true))) ? route('ttr.manage', $ttr->id) : null,
                    'index' => Qs::userIsStudent() ? null : route('tt.index'),
                ]),
            ];
        }, 'pages.support_team.timetables.show', $this->legacyShowData($ttr));
    }

    /** Data for the classic (Blade) view of a timetable. */
    protected function legacyShowData($ttr): array
    {
        $tms = $this->tt->getTimeSlotByTTR($ttr->id);
        $tts = $this->tt->getTimeTable(['ttr_id' => $ttr->id]);
        $key = $ttr->exam_id ? 'exam_date' : 'day';
        $days = $tts->unique($key)->pluck($key);
        $d_time = [];
        foreach ($days as $day) {
            foreach ($tms as $tm) {
                $d_time[] = ['day' => $day, 'time' => $tm->full, 'subject' => $tm->label && (!$tm->days || in_array($day, $tm->days, true)) ? $tm->nameOn($day) : (optional(optional($tts->where('ts_id', $tm->id)->where($key, $day)->first())->subject)->name)];
            }
        }

        return ['ttr' => $ttr, 'ttr_id' => $ttr->id, 'my_class' => $this->my_class->find($ttr->my_class_id), 'time_slots' => $tms, 'tts' => $tts, 'days' => $days,
            'd_time' => collect($d_time), 'exam_id' => $ttr->exam_id, 'exam' => $ttr->exam_id ? $this->exam->find($ttr->exam_id) : null];
    }

    public function print_record($ttr_id)
    {
        $ttr = $this->tt->findRecord($ttr_id);
        if (!$ttr || !$this->canSee($ttr)) {
            return redirect()->route('tt.index')->with('flash_danger', 'You can only see your own class timetable.');
        }

        return view('pages.support_team.timetables.print', $this->grid($ttr) + [
            'ttr' => $ttr,
            'my_class' => $this->my_class->find($ttr->my_class_id),
            'exam' => $ttr->exam_id ? $this->exam->find($ttr->exam_id) : null,
            's' => Setting::all()->flatMap(function ($s) { return [$s->type => $s->description]; }),
        ]);
    }

    public function store_record(TTRecordRequest $req)
    {
        $data = $req->all();
        $data['year'] = $this->year;
        $this->tt->createRecord($data);

        return Qs::jsonStoreOk();
    }

    public function update_record(TTRecordRequest $req, $id)
    {
        $data = $req->all();
        $this->tt->updateRecord($id, $data);

        return Qs::jsonUpdateOk();
    }

    public function delete_record($ttr_id)
    {
        if (!Qs::userIsSuperAdmin()) {
            return back()->with('flash_danger', __('msg.denied'));
        }
        $this->tt->deleteRecord($ttr_id);
        return back()->with('flash_success', __('msg.delete_ok'));
    }
}
