<?php

namespace App\Http\Controllers\SupportTeam;

use App\Support\Money;
use App\Helpers\Qs;
use App\Http\Controllers\Controller;
use App\Models\BusRoute;
use App\Models\FeeDiscount;
use App\Models\FeeOption;
use App\Models\StudentRecord;
use App\Support\Fees;
use App\Models\OptionalFeeCharge;
use App\Models\Payment;
use App\Models\Setting;
use App\Support\Notices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

/**
 * Finance configuration: prices for additional services (feeding,
 * extra-curricular, books), bus routes, and what admission notices contain.
 * School-fee breakdowns live on each fee in Fee setup.
 */
class FinanceConfigController extends Controller
{
    public function __construct()
    {
        $this->middleware('teamAccount');
    }

    public function index()
    {
        $year = Qs::getCurrentSession();

        // How many students currently use each option/route this session.
        $term = \App\Support\Fees::termNow($year);
        $optionUse = OptionalFeeCharge::where(['year' => $year, 'term' => $term])->whereNotNull('fee_option_id')
            ->groupBy('fee_option_id')->select('fee_option_id', DB::raw('count(*) as n'))->pluck('n', 'fee_option_id');
        $routeUse = OptionalFeeCharge::where(['year' => $year, 'term' => $term])->whereNotNull('bus_route_id')
            ->groupBy('bus_route_id')->select('bus_route_id', DB::raw('count(*) as n'))->pluck('n', 'bus_route_id');

        $policy = Qs::getSetting('admission_policy');

        return Inertia::render('Finance/Config', [
            'session' => $year,
            'groups' => collect(FeeOption::GROUPS)->map(function ($label, $key) { return ['key' => $key, 'label' => $label]; })->values(),
            'byLevel' => \App\Support\School::has('service_prices_by_level'),
            'classTypes' => DB::table('class_types')->orderBy('id')->get(['id', 'name'])->map(function ($t) { return ['id' => $t->id, 'name' => $t->name]; })->values(),
            // Counted from the school calendar when this term's dates are there; otherwise typed here.
            'termDays' => \App\Support\SchoolCalendar::current() ? null : (string) (Qs::getSetting('term_days') ?: ''),
            'options' => FeeOption::orderBy('group')->orderBy('sort')->orderBy('id')->get()->map(function ($o) use ($optionUse) {
                return [
                    'id' => $o->id,
                    'group' => $o->group,
                    'name' => $o->name,
                    'amount' => \App\Support\Money::r($o->amount),
                    'levels' => array_map('intval', (array) $o->class_type_ids),
                    'prices' => DB::table('fee_option_prices')->where('fee_option_id', $o->id)->pluck('amount', 'class_type_id')->map(function ($a) { return (string) \App\Support\Money::r($a); }),
                    'active' => $o->active,
                    'students' => (int) ($optionUse[$o->id] ?? 0),
                ];
            })->values(),
            'routes' => BusRoute::orderBy('name')->get()->map(function ($r) use ($routeUse) {
                return [
                    'id' => $r->id,
                    'name' => $r->name,
                    'amount_both' => \App\Support\Money::r($r->amount_both),
                    'amount_one_way' => \App\Support\Money::r($r->amount_one_way),
                    'active' => $r->active,
                    'students' => (int) ($routeUse[$r->id] ?? 0),
                ];
            })->values(),
            'discountItems' => collect(FeeDiscount::ITEMS)->map(function ($items, $group) { return ['label' => $group, 'items' => collect($items)->map(function ($l, $k) { return ['key' => $k, 'label' => $l]; })->values()]; })->values(),
            'early' => $this->earlyPaymentProps(),
            'discounts' => FeeDiscount::orderBy('next_term_only')->orderBy('name')->get()->map(function ($d) {
                return [
                    'id' => $d->id,
                    'name' => $d->name,
                    'kind' => $d->kind ?: 'percent',
                    'percent' => (float) $d->percent,
                    'amount' => (float) $d->amount,
                    'staff' => $d->staff,
                    'rates' => (object) $d->rateList(),
                    'summary' => $d->summary(),
                    'next_term_only' => (bool) $d->next_term_only,
                    'label' => $d->label(),
                    'active' => $d->active,
                    'students' => StudentRecord::where('grad', 0)->where(function ($q) use ($d) { $q->where('fee_discount_id', $d->id)->orWhere('next_discount_id', $d->id); })->count(),
                ];
            })->values(),
            'schoolFees' => Payment::where('year', $year)->withCount('items')->with('my_class')->orderBy('my_class_id')->get()->map(function ($p) {
                return [
                    'title' => $p->title,
                    'class' => optional($p->my_class)->name ?: 'All classes',
                    'category' => Payment::LABELS[$p->student_category ?: 'all'] ?? $p->student_category,
                    'amount' => \App\Support\Money::r($p->amount),
                    'items' => (int) $p->items_count,
                    'edit_url' => route('payments.edit', $p->id),
                ];
            })->values(),
            'notices' => [
                'payment_instructions' => (string) Qs::getSetting('payment_instructions'),
                'policy_name' => $policy ? basename($policy) : null,
                'policy_url' => $policy ? asset('storage/'.$policy) : null,
                'mail_ready' => Notices::mailConfigured(),
                'sms_driver' => config('sms.driver'),
                'sms_ready' => Notices::smsConfigured(),
            ],
            'urls' => [
                'options' => route('finance.options.store'),
                'termDays' => route('finance.term_days'),
                'option' => route('finance.options.update', ':id'),
                'routes' => route('finance.routes.store'),
                'route' => route('finance.routes.update', ':id'),
                'notices' => route('finance.notices'),
                'discounts' => route('finance.discounts.store'),
                'early' => route('finance.early_payment'),
                'discount' => route('finance.discounts.update', ':id'),
                'fee_setup' => route('payments.index'),
                'fee_create' => route('payments.create'),
            ],
        ]);
    }

    public function storeOption(Request $req)
    {
        $d = $this->validateOption($req);
        $d['sort'] = (int) FeeOption::where('group', $d['group'])->max('sort') + 1;
        $o = FeeOption::create($d);
        $this->savePrices($o->id, $req);

        return Qs::jsonStoreOk();
    }

    public function updateOption(Request $req, $fee_option)
    {
        FeeOption::findOrFail($fee_option)->update($this->validateOption($req));
        $this->savePrices((int) $fee_option, $req);

        return Qs::jsonUpdateOk();
    }

    /** Prices per class type, sent as JSON {class_type_id: amount}; an empty amount uses the service's own price. */
    protected function savePrices(int $optionId, Request $req): void
    {
        if (!\App\Support\School::has('service_prices_by_level') || !$req->has('prices')) return;
        DB::table('fee_option_prices')->where('fee_option_id', $optionId)->delete();
        foreach ((array) json_decode((string) $req->input('prices'), true) as $type => $amount) {
            if ($amount === '' || $amount === null || !is_numeric($amount) || $amount < 0) continue;
            DB::table('fee_option_prices')->insert(['fee_option_id' => $optionId, 'class_type_id' => (int) $type, 'amount' => \App\Support\Money::r($amount), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** School days in the current term (charging services by the days left). */
    public function termDays(Request $req)
    {
        $d = $req->validate(['term_days' => 'nullable|integer|min:1|max:200'], [], ['term_days' => 'school days']);
        DB::table('settings')->updateOrInsert(['type' => 'term_days'], ['description' => (string) ($d['term_days'] ?? '')]);

        return Qs::json('Saved.', true);
    }

    public function destroyOption($fee_option)
    {
        $o = FeeOption::findOrFail($fee_option);
        if (OptionalFeeCharge::where('fee_option_id', $o->id)->exists()) {
            // Keep history intact: an option students were billed for is switched off instead.
            $o->update(['active' => false]);
            return back()->with('flash_success', $o->name.' is used on student invoices, so it was deactivated instead of deleted.');
        }
        $o->delete();

        return back()->with('flash_success', __('msg.del_ok'));
    }

    public function storeRoute(Request $req)
    {
        BusRoute::create($this->validateRoute($req));

        return Qs::jsonStoreOk();
    }

    public function updateRoute(Request $req, $bus_route)
    {
        BusRoute::findOrFail($bus_route)->update($this->validateRoute($req, $bus_route));

        return Qs::jsonUpdateOk();
    }

    public function destroyRoute($bus_route)
    {
        $r = BusRoute::findOrFail($bus_route);
        if (OptionalFeeCharge::where('bus_route_id', $r->id)->exists()) {
            $r->update(['active' => false]);
            return back()->with('flash_success', $r->name.' is used on student invoices, so it was deactivated instead of deleted.');
        }
        $r->delete();

        return back()->with('flash_success', __('msg.del_ok'));
    }

    public function storeDiscount(Request $req)
    {
        FeeDiscount::create($this->validateDiscount($req));

        return Qs::jsonStoreOk();
    }

    public function updateDiscount(Request $req, $fee_discount)
    {
        $d = FeeDiscount::findOrFail($fee_discount);
        $old = [$d->kind, $d->rateList(), (float) $d->amount, (bool) $d->next_term_only];
        $d->update($this->validateDiscount($req, $d));

        // A new rate changes what students on this discount owe this session (bills with their own discount stay).
        if ($old != [$d->kind, $d->rateList(), (float) $d->amount, (bool) $d->next_term_only]) {
            StudentRecord::where('grad', 0)->where('fee_discount_id', $d->id)->get()->each(function ($sr) {
                Fees::applyDiscount($sr);
            });
        }

        return Qs::jsonUpdateOk();
    }

    public function destroyDiscount($fee_discount)
    {
        $d = FeeDiscount::findOrFail($fee_discount);
        if (StudentRecord::where('fee_discount_id', $d->id)->orWhere('next_discount_id', $d->id)->exists()) {
            $d->update(['active' => false]);
            return back()->with('flash_success', $d->name.' is assigned to students, so it was deactivated instead of deleted. Their discount stays until you change it on their record.');
        }
        $d->delete();

        return back()->with('flash_success', __('msg.del_ok'));
    }

    /** A percentage for each item covered ("rates"), or a fixed amount off tuition for an older type. */
    protected function validateDiscount(Request $req, ?FeeDiscount $was = null): array
    {
        $fixed = $req->input('kind') === 'fixed';
        $rates = json_decode((string) $req->input('rates'), true);
        if (!is_array($rates) && $req->filled('percent')) $rates = ['tuition' => $req->input('percent')];
        $keys = array_merge(...array_values(array_map('array_keys', FeeDiscount::ITEMS)));
        $rates = array_filter(array_intersect_key((array) $rates, array_flip($keys)), function ($v) { return $v !== null && $v !== '' && (!is_numeric($v) || (float) $v != 0); });
        $req->merge(['rates' => $fixed ? null : $rates]);
        $limits = 'Enter percentages from 0 to 100.';
        $d = $req->validate([
            'name' => 'required|string|max:100|unique:fee_discounts,name'.($was ? ','.$was->id : ''),
            'rates' => $fixed ? 'nullable' : 'required|array|min:1',
            'rates.*' => 'numeric|min:0.01|max:100',
            'amount' => ($fixed ? 'required|' : 'nullable|').Money::rule().'|min:0.01',
        ], ['rates.required' => 'Enter a percentage for at least one item.', 'rates.*.numeric' => $limits, 'rates.*.min' => $limits, 'rates.*.max' => $limits], ['amount' => 'Amount']);
        $clean = $fixed ? null : array_map(function ($v) { return round((float) $v, 2); }, $rates);

        return [
            'name' => $d['name'], 'kind' => $fixed ? 'fixed' : 'percent', 'amount' => $fixed ? $d['amount'] : null,
            'rates' => $clean, 'percent' => $clean ? max($clean) : 0,
            'next_term_only' => $req->has('next_term_only') ? $req->boolean('next_term_only') : (bool) optional($was)->next_term_only,
            'staff' => $req->has('staff') ? $req->boolean('staff') : (bool) optional($was)->staff,
            'active' => $req->boolean('active', true),
        ];
    }

    /** Early payment for this term or next term, as set. */
    protected function earlyPaymentProps(): array
    {
        $year = Qs::getCurrentSession();
        $term = \App\Support\Fees::termNow($year);
        [$nYear, $nTerm] = \App\Support\Fees::nextTerm($year, $term);
        $name = function ($y, $t) { return ['1st', '2nd', '3rd'][$t - 1].' Term '.str_replace('-', ' – ', $y); };
        $s = \App\Support\EarlyPayment::setting();
        $terms = [['value' => $nYear.':'.$nTerm, 'label' => $name($nYear, $nTerm)], ['value' => $year.':'.$term, 'label' => $name($year, $term)]];
        if ($s && !in_array($s['year'].':'.$s['term'], array_column($terms, 'value'), true)) $s = null;

        return ['terms' => $terms, 'term' => $s ? $s['year'].':'.$s['term'] : $nYear.':'.$nTerm, 'percent' => $s ? (float) $s['percent'] : null, 'pay_by' => $s['pay_by'] ?? null];
    }

    public function saveEarlyPayment(Request $req)
    {
        if ($req->boolean('remove')) {
            \App\Support\EarlyPayment::save(null);
            return Qs::json('Early payment removed.', true);
        }
        $d = $req->validate([
            'term' => ['required', \Illuminate\Validation\Rule::in(array_column($this->earlyPaymentProps()['terms'], 'value'))],
            'percent' => 'required|numeric|min:0.01|max:100',
            'pay_by' => ['required', 'date_format:Y-m-d', function ($a, $v, $fail) {
                if ($v < now()->toDateString()) $fail('This date has passed.');
            }],
        ], [], ['term' => 'Term', 'percent' => 'Off tuition', 'pay_by' => 'Pay by']);
        [$year, $term] = explode(':', $d['term']);
        \App\Support\EarlyPayment::save(['year' => $year, 'term' => (int) $term, 'percent' => round((float) $d['percent'], 2), 'pay_by' => $d['pay_by']]);

        return Qs::json('Early payment saved.', true);
    }

    public function saveNotices(Request $req)
    {
        $req->validate([
            'payment_instructions' => 'nullable|string|max:2000',
            'policy' => 'nullable|file|mimes:pdf,doc,docx|max:10240',
            'remove_policy' => 'nullable|boolean',
        ], [], ['policy' => 'School policy document']);

        Setting::updateOrCreate(['type' => 'payment_instructions'], ['description' => (string) $req->payment_instructions]);

        $current = Qs::getSetting('admission_policy');
        if ($req->hasFile('policy') || $req->boolean('remove_policy')) {
            if ($current) {
                Storage::disk('public')->delete($current);
            }
            $path = null;
            if ($req->hasFile('policy')) {
                $file = $req->file('policy');
                $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $file->getClientOriginalName());
                $path = $file->storeAs('uploads/policies', $name, 'public');
            }
            Setting::updateOrCreate(['type' => 'admission_policy'], ['description' => (string) $path]);
        }

        return Qs::jsonUpdateOk();
    }

    protected function validateOption(Request $req): array
    {
        $d = $req->validate([
            'group' => 'required|in:'.implode(',', array_keys(FeeOption::GROUPS)),
            'name' => 'required|string|max:100',
            'amount' => 'required|'.Money::rule().'|min:0',
            'active' => 'nullable|boolean',
            'levels' => 'nullable|string|max:200',
        ], [], ['group' => 'Service type', 'amount' => 'Price']);
        $d['active'] = $req->boolean('active', true);
        $levels = array_filter(array_map('intval', explode(',', (string) ($d['levels'] ?? ''))));
        $d['class_type_ids'] = DB::table('class_types')->whereIn('id', $levels)->orderBy('id')->pluck('id')->map(function ($v) { return (int) $v; })->all() ?: null;
        unset($d['levels']);

        return $d;
    }

    protected function validateRoute(Request $req, $id = null): array
    {
        $d = $req->validate([
            'name' => 'required|string|max:100|unique:bus_routes,name'.($id ? ','.$id : ''),
            'amount_both' => 'required|'.Money::rule().'|min:0',
            'amount_one_way' => 'nullable|'.Money::rule().'|min:0',
            'active' => 'nullable|boolean',
        ], [], ['name' => 'Location', 'amount_both' => 'Both-ways price', 'amount_one_way' => 'One-way price']);

        // One way (in or out) defaults to half the both-ways price.
        $d['amount_one_way'] = $req->filled('amount_one_way') ? \App\Support\Money::r($req->amount_one_way) : \App\Support\Money::r(round($d['amount_both'] / 2));
        $d['active'] = $req->boolean('active', true);

        return $d;
    }
}
