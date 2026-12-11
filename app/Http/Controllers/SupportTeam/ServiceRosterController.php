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

    /** Rows for next term's students not billed yet: what they will be billed when the term starts. */
    protected function nextTermRows(string $group, string $year, string $key, array $billed): \Illuminate\Support\Collection
    {
        $term = \App\Support\Fees::termNow($year);
        $students = DB::table('student_records as sr')->join('users as u', 'u.id', '=', 'sr.user_id')
            ->leftJoin('my_classes as mc', 'mc.id', '=', 'sr.my_class_id')->leftJoin('sections as s', 's.id', '=', 'sr.section_id')
            ->where('sr.grad', 0)->whereNotIn('sr.user_id', $billed)
            ->where(function ($q) { $q->whereNull('sr.status')->orWhere('sr.status', '!=', 'away'); })
            ->get(['sr.id', 'sr.user_id', 'sr.adm_no', 'sr.my_class_id', 'u.name', 'u.photo', 'mc.name as class_name', 's.name as section_name']);
        // On the bus this term with no route (brought over without one): nothing to carry into next term.
        $noRoute = $group === 'bus' && !\App\Support\School::has('services_no_carry_over') ? OptionalFeeCharge::where(['group' => 'bus', 'year' => $year, 'term' => $term])
            ->where(function ($q) { $q->whereNull('bus_route_id')->orWhere('bus_route_id', 0); })->get()->keyBy('student_id') : collect();
        $routes = BusRoute::pluck('name', 'id');

        return $students->map(function ($st) use ($group, $key, $noRoute, $routes) {
            $sr = \App\Models\StudentRecord::find($st->id);
            $plan = \App\Support\Fees::plannedServices($sr, $key);
            $sel = $plan ?? \App\Support\Fees::nextServices($sr, Qs::getCurrentSession());
            $lines = collect(\App\Support\Fees::chargesFromSelection($sel, (int) $st->user_id))->where('group', $group)->values();
            $missing = $lines->isEmpty() && $plan === null && $noRoute->has($st->user_id);
            if ($lines->isEmpty() && !$missing) return null;
            $amount = \App\Support\Money::r($lines->sum('amount'));
            $busLine = $lines->firstWhere('bus_route_id', '!=', null);

            return [
                'id' => Qs::hash($st->user_id), 'name' => $st->name, 'photo' => $st->photo, 'adm_no' => $st->adm_no,
                'class_id' => $st->my_class_id, 'class' => trim($st->class_name.' '.$st->section_name),
                'options' => $lines->pluck('fee_option_id')->filter()->map(function ($v) { return (int) $v; })->values(),
                'route_id' => $busLine ? (int) $busLine['bus_route_id'] : null,
                'route' => $busLine ? ($routes[$busLine['bus_route_id']] ?? null) : null,
                'direction' => $busLine ? $busLine['bus_direction'] : null,
                'lines' => $missing
                    ? [['label' => $noRoute[$st->user_id]->label, 'amount' => 0.0, 'paid' => 0.0, 'balance' => 0.0]]
                    : $lines->map(function ($l) { return ['label' => $l['label'], 'amount' => \App\Support\Money::r($l['amount']), 'paid' => 0.0, 'balance' => \App\Support\Money::r($l['amount'])]; })->all(),
                'amount' => $amount, 'paid' => 0.0, 'balance' => $amount,
                'pending' => $missing ? 'route' : 'next',
                'invoice_url' => route('payments.invoice', Qs::hash($st->user_id)),
            ];
        })->filter()->values();
    }

    /** "year:term" of this term and of next term: the terms students can be added to. */
    protected static function addableTerms(): array
    {
        $year = Qs::getCurrentSession();
        $term = \App\Support\Fees::termNow($year);
        [$nYear, $nTerm] = \App\Support\Fees::nextTerm($year, $term);

        return ['current' => $year.':'.$term, 'next' => $nYear.':'.$nTerm];
    }

    /** Users with full access to Services (Roles and permissions): give a service to the chosen students for the term chosen on the page: this term (billed now) or next term (billed when it starts). */
    public function add(Request $req, $group)
    {
        if (!\App\Support\Permissions::allows('finance.services.add', 'POST') || $group === 'sales') abort(403);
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
        $terms = self::addableTerms();
        if (!in_array($req->input('period'), $terms, true)) return Qs::json('Choose this term or next term.', false);
        if ($req->input('period') === $terms['next']) {
            foreach ($ids as $sid) {
                $sr = \App\Models\StudentRecord::where(['user_id' => $sid, 'grad' => 0])->first();
                if (!$sr) continue;
                $now = \App\Support\Fees::nextServices($sr, $year);
                $sel = $add($now);
                if ($sel == $now) continue;
                \App\Support\Fees::planServices($sr, $year, $sel);
                $added++;
            }
            return Qs::json($added ? "Added for {$added} student".($added === 1 ? '' : 's').', billed when the term starts.' : 'They already have it next term.', true);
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
        $current = Qs::getCurrentSession();
        // The Academic Period filter of the finance pages: the terms chosen (this term by default).
        $sel = \App\Support\TermSelection::fromRequest($req);
        $periods = $sel->periods();
        $year = $periods ? max(array_keys($periods)) : $current;

        $charges = DB::table('optional_fee_charges as c')
            ->join('users as u', 'u.id', '=', 'c.student_id')
            ->leftJoin('student_records as sr', 'sr.user_id', '=', 'c.student_id')
            ->leftJoin('my_classes as mc', 'mc.id', '=', 'sr.my_class_id')
            ->leftJoin('sections as s', 's.id', '=', 'sr.section_id')
            ->leftJoin('bus_routes as br', 'br.id', '=', 'c.bus_route_id')
            ->where('c.group', $group)
            ->where(function ($q) use ($group, $periods, $sel) {
                if (!$periods) return $q->whereRaw('1 = 0');
                if ($group === 'sales') return $q->whereIn('c.year', array_keys($periods))->where(function ($q) use ($sel) { $sel->apply($q, 'c.created_at'); });
                foreach ($periods as $session => $terms) {
                    $q->orWhere(function ($q) use ($session, $terms) { $q->where('c.year', $session)->whereIn('c.term', $terms); });
                }
            })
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

        // Next term, before it is billed: the students who will be billed (planned or carried over from this
        // term) at the prices they will be billed; on the bus, also those on it this term with no route.
        $addable = self::addableTerms();
        if ($group !== 'sales' && count($sel->keys) === 1 && $sel->keys[0] === $addable['next']) {
            $rows = $rows->concat($this->nextTermRows($group, $current, $sel->keys[0], $charges->pluck('student_id')->unique()->all()))->sortBy('name')->values();
        }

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

        // Students can be added when one term is chosen: this term or next term.
        $addable = self::addableTerms();
        $addTerm = $group !== 'sales' && \App\Support\Permissions::allows('finance.services.add', 'POST') && count($sel->keys) === 1 && in_array($sel->keys[0], $addable, true)
            ? ['key' => $sel->keys[0], 'label' => $sel->label(), 'next' => $sel->keys[0] === $addable['next']] : null;

        return Inertia::render('Finance/Services', [
            'group' => $group,
            'label' => OptionalFeeCharge::GROUPS[$group],
            'selection' => $sel->toArray(),
            'addTerm' => $addTerm,
            'rows' => $rows,
            'options' => $options,
            'routes' => $group === 'bus' ? $routes : [],
            'directions' => collect(BusRoute::DIRECTIONS)->map(function ($label, $value) { return compact('value', 'label'); })->values(),
            'classes' => ClassOrder::sort(DB::table('my_classes')->select('id', 'name', 'class_type_id')->get())->map(function ($c) { return ['value' => $c->id, 'label' => $c->name]; })->values(),
            'urls' => ['self' => route('finance.services', $group), 'config' => route('finance.config'),
                'add' => $addTerm ? route('finance.services.add', $group) : null],
            'pupils' => $addTerm
                ? DB::table('student_records as sr')->join('users as u', 'u.id', '=', 'sr.user_id')->where('sr.grad', 0)->orderBy('u.name')
                    ->get(['sr.user_id', 'u.name', 'sr.my_class_id'])->map(function ($s) { return ['id' => Qs::hash($s->user_id), 'name' => $s->name, 'class' => (int) $s->my_class_id]; })->values()
                : [],
        ]);
    }
}
