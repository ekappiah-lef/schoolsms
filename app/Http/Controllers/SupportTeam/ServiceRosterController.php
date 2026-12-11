<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Controllers\Controller;
use App\Models\BusRoute;
use App\Models\OptionalFeeCharge;
use App\Support\ClassOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * Feeding / Bus / Extra-curricular / Books: every student on the service this
 * session, what they take, and what they have paid. Filtering happens in the page.
 */
class ServiceRosterController extends Controller
{
    public function __construct()
    {
        $this->middleware('teamAccount');
    }

    /** Admins: give a service to the chosen students: billed now for the whole of this term, or from next term. */
    public function add(Request $req, $group)
    {
        if (!Qs::userIsTeamAdmin() || $group === 'sales') abort(403);
        $year = Qs::getCurrentSession();
        $ids = collect(explode(',', (string) $req->input('students')))->map(function ($h) { return (int) Qs::decodeHash(trim($h)); })->filter()->unique();
        if ($ids->isEmpty()) return Qs::json('Choose at least one student.', false);
        $route = null;
        if ($group === 'bus') {
            $route = BusRoute::where('active', true)->find((int) $req->input('route'));
            if (!$route || !isset(BusRoute::DIRECTIONS[$req->input('direction')])) return Qs::json('Choose the route and direction.', false);
        } elseif (!DB::table('fee_options')->where(['id' => (int) $req->input('option'), 'group' => $group, 'active' => 1])->exists()) {
            return Qs::json('Choose the service.', false);
        }
        $add = function (array $sel) use ($group, $route, $req) {
            if ($group === 'bus') { $sel['bus_route_id'] = $route->id; $sel['bus_direction'] = $req->input('direction'); }
            else { $sel[$group] = array_values(array_unique(array_merge(array_map('intval', (array) ($sel[$group] ?? [])), [(int) $req->input('option')]))); }
            return $sel;
        };
        $added = 0;
        if ($req->input('term') === 'next') {
            foreach ($ids as $sid) {
                $sr = \App\Models\StudentRecord::where(['user_id' => $sid, 'grad' => 0])->first();
                if (!$sr) continue;
                $now = \App\Support\Fees::nextServices($sr, $year);
                $sel = $add($now);
                if ($sel == $now) continue;
                \App\Support\Fees::planServices($sr, $year, $sel);
                $added++;
            }
            return Qs::json($added ? "Added from next term for {$added} student".($added === 1 ? '' : 's').'.' : 'They already have it from next term.', true);
        }
        foreach ($ids as $sid) {
            if (!DB::table('student_records')->where(['user_id' => $sid, 'grad' => 0])->exists()) continue;
            $sel = $add(\App\Support\Fees::selectionFor($sid, $year));
            $before = OptionalFeeCharge::where(['student_id' => $sid, 'year' => $year])->count();
            \App\Support\Fees::syncOptional($sid, $year, $sel);
            if (OptionalFeeCharge::where(['student_id' => $sid, 'year' => $year])->count() > $before) $added++;
        }

        return Qs::json($added ? "Added for {$added} student".($added === 1 ? '' : 's').'.' : 'They already have it this term.', true);
    }

    public function show(Request $req, $group)
    {
        $years = OptionalFeeCharge::where('group', $group)->distinct()->orderByDesc('year')->pluck('year');
        $current = Qs::getCurrentSession();
        $year = $years->contains($req->query('year')) ? $req->query('year') : $current;
        // Services are billed term by term: the roster shows one term (this term by default). Sales: the whole year.
        $term = in_array((int) $req->query('term'), [1, 2, 3], true) ? (int) $req->query('term') : \App\Support\Fees::termNow($year);

        $charges = DB::table('optional_fee_charges as c')
            ->join('users as u', 'u.id', '=', 'c.student_id')
            ->leftJoin('student_records as sr', 'sr.user_id', '=', 'c.student_id')
            ->leftJoin('my_classes as mc', 'mc.id', '=', 'sr.my_class_id')
            ->leftJoin('sections as s', 's.id', '=', 'sr.section_id')
            ->leftJoin('bus_routes as br', 'br.id', '=', 'c.bus_route_id')
            ->where('c.group', $group)->where('c.year', $year)
            ->when($group !== 'sales', function ($q) use ($term) { $q->where('c.term', $term); })
            ->select('c.*', 'u.name', 'u.photo', 'sr.adm_no', 'sr.my_class_id', 'mc.name as class_name', 's.name as section_name', 'br.name as route_name')
            ->orderBy('u.name')->get();

        // Class during the chosen year (from that year's fee records), so past years read correctly.
        $classOf = \App\Support\FinanceSummary::classesInYear($year);
        $classNames = DB::table('my_classes')->pluck('name', 'id');
        $isCurrent = $year === $current;

        $rows = $charges->groupBy('student_id')->map(function ($g) use ($classOf, $classNames, $isCurrent) {
            $f = $g->first();
            $classId = $classOf[$f->student_id] ?? $f->my_class_id;
            $amount = \App\Support\Money::r($g->sum('amount'));
            $paid = \App\Support\Money::r($g->sum('amt_paid'));
            $bus = $g->firstWhere('bus_route_id', '!=', null);

            return [
                'id' => Qs::hash($f->student_id),
                'name' => $f->name,
                'photo' => $f->photo,
                'adm_no' => $f->adm_no,
                'class_id' => $classId,
                'class' => $isCurrent ? trim($f->class_name.' '.$f->section_name) : ($classNames[$classId] ?? ''),
                // What the student takes: option ids (feeding, activities, books) or route + direction (bus).
                'options' => $g->pluck($g->first()->group === 'sales' ? 'inventory_item_id' : 'fee_option_id')->filter()->map(function ($v) { return (int) $v; })->unique()->values(),
                'route_id' => $bus ? (int) $bus->bus_route_id : null,
                'route' => $bus ? $bus->route_name : null,
                'direction' => $bus ? $bus->bus_direction : null,
                'lines' => $g->map(function ($c) {
                    return ['label' => $c->label, 'amount' => \App\Support\Money::r($c->amount), 'paid' => \App\Support\Money::r($c->amt_paid), 'balance' => max(\App\Support\Money::r($c->amount) - \App\Support\Money::r($c->amt_paid), 0)];
                })->values(),
                'amount' => $amount,
                'paid' => $paid,
                'balance' => max($amount - $paid, 0),
                'invoice_url' => route('payments.invoice', Qs::hash($f->student_id)),
            ];
        })->values();

        // Filter choices: every option/route seen on charges plus the active catalogue.
        if ($group === 'sales') {
            $optionNames = collect();
            $catalogue = DB::table('inventory_items')->orderBy('category')->orderBy('name')->pluck('name', 'id');
        } else {
            $optionNames = $charges->whereNotNull('fee_option_id')->pluck('label', 'fee_option_id');
            $catalogue = DB::table('fee_options')->where('group', $group)->orderBy('sort')->pluck('name', 'id');
        }
        $options = $catalogue->union($optionNames)->map(function ($name, $id) { return ['value' => (int) $id, 'label' => $name]; })->values();

        $routes = BusRoute::orderBy('name')->get()->map(function ($r) { return ['value' => $r->id, 'label' => $r->name, 'both' => \App\Support\Money::r($r->amount_both), 'one_way' => \App\Support\Money::r($r->amount_one_way)]; })->values();

        return Inertia::render('Finance/Services', [
            'group' => $group,
            'label' => OptionalFeeCharge::GROUPS[$group],
            'year' => $year,
            'term' => $group === 'sales' ? null : $term,
            'years' => $years->push($current)->unique()->sort()->reverse()->values(),
            'rows' => $rows,
            'options' => $options,
            'routes' => $group === 'bus' ? $routes : [],
            'directions' => collect(BusRoute::DIRECTIONS)->map(function ($label, $value) { return compact('value', 'label'); })->values(),
            'classes' => ClassOrder::sort(DB::table('my_classes')->select('id', 'name', 'class_type_id')->get())->map(function ($c) { return ['value' => $c->id, 'label' => $c->name]; })->values(),
            'urls' => ['self' => route('finance.services', $group), 'config' => route('finance.config'),
                'add' => $group !== 'sales' && Qs::userIsTeamAdmin() ? route('finance.services.add', $group) : null],
            'pupils' => $group !== 'sales' && Qs::userIsTeamAdmin() && $year === $current
                ? DB::table('student_records as sr')->join('users as u', 'u.id', '=', 'sr.user_id')->where('sr.grad', 0)->orderBy('u.name')
                    ->get(['sr.user_id', 'u.name', 'sr.my_class_id'])->map(function ($s) { return ['id' => Qs::hash($s->user_id), 'name' => $s->name, 'class' => (int) $s->my_class_id]; })->values()
                : [],
        ]);
    }
}
