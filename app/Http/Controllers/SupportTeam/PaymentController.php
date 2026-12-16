<?php

namespace App\Http\Controllers\SupportTeam;

use App\Support\Money;
use App\Helpers\Qs;
use App\Helpers\Pay;
use App\Helpers\Ui;
use App\Http\Controllers\Controller;
use App\Support\ClassOrder;
use App\Support\Fees;
use App\Support\Notices;
use App\Models\Payment;
use App\Models\OptionalFeeCharge;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use App\Http\Requests\Payment\PaymentCreate;
use App\Http\Requests\Payment\PaymentUpdate;
use App\Models\Setting;
use App\Repositories\MyClassRepo;
use App\Repositories\PaymentRepo;
use App\Repositories\StudentRepo;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use PDF;

class PaymentController extends Controller
{
    protected $my_class, $pay, $student, $year;

    public function __construct(MyClassRepo $my_class, PaymentRepo $pay, StudentRepo $student)
    {
        $this->my_class = $my_class;
        $this->pay = $pay;
        $this->year = Qs::getCurrentSession();
        $this->student = $student;

        $this->middleware('teamAccount');
    }

    public function index()
    {
        if (!Ui::isClassic()) {
            // Open the current session straight away instead of an empty year picker.
            $years = $this->pay->getPaymentYears()->pluck('year');
            $year = $years->contains($this->year) ? $this->year : $years->sort()->last();
            return Inertia::render('Payments/Index', $this->feeSetupProps($year));
        }

        $d['selected'] = false;
        $d['years'] = $this->pay->getPaymentYears();

        return view('pages.support_team.payments.index', $d);
    }

    public function show($year)
    {
        $d['payments'] = $p = $this->pay->getPayment(['year' => $year])->get();

        if(($p->count() < 1)){
            return Qs::goWithDanger('payments.index');
        }

        return Ui::render('Payments/Index', function () use ($year) {
            return $this->feeSetupProps($year);
        }, 'pages.support_team.payments.index', function () use ($d, $year) {
            $d['selected'] = true;
            $d['my_classes'] = $this->my_class->all();
            $d['years'] = $this->pay->getPaymentYears();
            $d['year'] = $year;
            return $d;
        });
    }

    public function select_year(Request $req)
    {
        return Qs::goToRoute(['payments.show', $req->year]);
    }

    public function create(Request $req)
    {
        // Duplicate: the new fee starts as a copy of another (choose the class, adjust the amounts).
        $from = $req->filled('from') ? $this->pay->find(Qs::decodeHash($req->query('from'))) : null;

        return Ui::render('Payments/Form', function () use ($from) {
            return [
                'mode' => 'create',
                'copy' => $from ? [
                    'title' => $from->title,
                    'student_category' => $from->student_category ?: 'all',
                    'term' => $from->term,
                    'description' => $from->description,
                    'amount' => Money::r($from->amount),
                    'items' => $from->items->map(function ($i) { return ['name' => $i->name, 'amount' => Money::r($i->amount)]; })->values(),
                    'class' => optional($from->my_class)->name,
                ] : null,
                'session' => $this->year,
                'classes' => ClassOrder::sort($this->my_class->all())->map(function ($c) {
                    return ['id' => $c->id, 'name' => $c->name];
                })->values(),
                'categories' => $this->categoryOptions(),
                'feeItems' => \App\Support\Lists::get('fee_items'),
                'currentTerm' => \App\Support\FinancePeriod::termOf(now())[1],
                'urls' => ['submit' => route('payments.store'), 'index' => route('payments.index')],
            ];
        }, 'pages.support_team.payments.create', function () {
            $d['my_classes'] = $this->my_class->all();
            return $d;
        });
    }

    public function invoice($st_id, $year = NULL)
    {
        if(!$st_id) {return Qs::goWithDanger();}

        $inv = $year ? $this->pay->getAllMyPR($st_id, $year) : $this->pay->getAllMyPR($st_id);

        $d['sr'] = $sr = $this->student->findByUserId($st_id)->first();
        if(!$sr) {return Qs::goWithDanger('payments.manage', __('msg.srnf'));}
        $pr = $inv->get();
        $d['uncleared'] = $pr->where('paid', 0);
        $d['cleared'] = $pr->where('paid', 1);

        return Ui::render('Payments/Invoice', function () use ($sr, $year, $st_id) {
            $sr->loadMissing(['my_class', 'section']);

            return [
                'student' => [
                    'name' => $sr->user->name,
                    'photo' => $sr->user->photo,
                    'adm_no' => $sr->adm_no,
                    'class' => trim(optional($sr->my_class)->name.' '.optional($sr->section)->name),
                    'category' => Fees::categoryFor($sr, $this->year),
                    'profile_url' => route('students.show', Qs::hash($sr->id)),
                ],
                'year' => $year,
                'years' => Pay::getYears($st_id)->merge(OptionalFeeCharge::where('student_id', $st_id)->pluck('year'))->filter()->unique()->sort()->reverse()->values(),
                'statement' => Fees::statement((int) $st_id, $year, true),
                'invoice' => Fees::termInvoice((int) $st_id),
                // Next term's bill (school fees and services as they will be billed), once its fees are set.
                'nextInvoice' => Fees::nextTermBill($sr),
                // This term's report card, for schools that hold it back while fees are owed: the accountant sends it once paid.
                'report' => \App\Support\School::has('report_after_fees_cleared') ? \App\Support\ReportRelease::forStudent((int) $st_id) : null,
                'parentPhone' => optional($sr->my_parent)->phone,
                'momoTest' => config('momo.driver') === 'fake',
                'urls' => [
                    'sendInvoice' => route('payments.send_invoice', Qs::hash($st_id)),
                    'sendReport' => route('payments.send_report', Qs::hash($st_id)),
                    'momo' => \App\Support\MoMo::configured() ? route('payments.momo', Qs::hash($st_id)) : null,
                    'paystack' => \App\Support\Paystack::configured() ? route('payments.paystack', Qs::hash($st_id)) : null,
                    'all' => route('payments.invoice', Qs::hash($st_id)),
                    'year' => route('payments.invoice', [Qs::hash($st_id), ':year']),
                    'manage' => route('payments.manage', $sr->my_class_id),
                    'link' => Notices::statementUrl((int) $st_id),
                ],
            ];
        }, 'pages.support_team.payments.invoice', $d);
    }

    /** Send this term's report card to the parents (fees paid in full, marks approved). */
    public function sendReport($st_id)
    {
        [$ok, $msg] = \App\Support\ReportRelease::sendNow((int) $st_id);

        return Qs::json($msg, $ok);
    }

    /** Email + SMS the current term's invoice (with balance brought forward) to one student's parent. */
    public function sendInvoice($st_id)
    {
        $sr = $this->student->findByUserId($st_id)->first();
        if (!$sr) {
            return Qs::json(__('msg.srnf'), false);
        }
        $results = collect(Notices::sendInvoice($sr));
        $sent = $results->where('status', 'sent')->count();

        return Qs::json($sent ? "Invoice sent ({$sent} message".($sent === 1 ? '' : 's').').' : 'Invoice not sent: '.($results->pluck('error')->filter()->first() ?: 'no parent contact on record.'), (bool) $sent);
    }

    /** Send the current term's invoice to every parent in a class. */
    public function sendClassInvoices($class_id)
    {
        $students = $this->student->getRecord(['my_class_id' => $class_id])->get();
        $sent = 0;
        $held = 0;
        $clear = 0;
        foreach ($students as $sr) {
            $invoice = Fees::termInvoice($sr->user_id);
            if (Money::r($invoice['total']) <= 0) { $clear++; continue; }
            $r = collect(Notices::sendInvoice($sr, $invoice));
            $r->where('status', 'sent')->count() ? $sent++ : $held++;
        }

        return Qs::json("Invoices sent for {$sent} of {$students->count()} students".($clear ? " ({$clear} owe nothing)" : '').($held ? " ({$held} not sent: demo mode or no contact)" : '').'.', true);
    }

    /**
     * Bills to every parent, a few students per request (the page calls it until done):
     * kind "current" = this term's invoice, "next" = next term's bill (for the week the school vacates).
     */
    public function sendAllBills(Request $req)
    {
        $kind = $req->input('kind') === 'next' ? 'next' : 'current';
        $offset = max((int) $req->input('offset'), 0);
        $all = \App\Models\StudentRecord::where('grad', 0)->orderBy('id');
        $total = (clone $all)->count();
        $sent = $held = $notSet = $clear = 0;
        foreach ((clone $all)->skip($offset)->take(15)->get() as $sr) {
            $bill = $kind === 'next' ? Fees::nextTermBill($sr) : Fees::termInvoice($sr->user_id);
            if ($kind === 'next' && !$bill) { $notSet++; continue; }
            if (Money::r($bill['total']) <= 0) { $clear++; continue; }
            collect(Notices::sendInvoice($sr, $bill))->where('status', 'sent')->count() ? $sent++ : $held++;
        }
        $next = min($offset + 15, $total);
        if ($kind === 'next' && $next >= $total) \App\Support\NextBills::markSent();

        return response()->json(['ok' => true, 'sent' => $sent, 'held' => $held, 'not_set' => $notSet, 'clear' => $clear, 'next' => $next, 'total' => $total, 'done' => $next >= $total]);
    }

    /** Fee reminders now (the same message as the scheduled ones), 15 students at a time so the page shows progress. */
    public function feeReminders(Request $req)
    {
        $offset = max((int) $req->input('offset'), 0);
        $all = \App\Support\FeeReminders::students();
        $total = (clone $all)->count();
        $owing = $sent = $held = 0;
        foreach ((clone $all)->skip($offset)->take(15)->get() as $sr) {
            $n = \App\Support\FeeReminders::send($sr);
            if ($n === null) continue;
            $owing++;
            $n ? $sent++ : $held++;
        }
        $next = min($offset + 15, $total);
        if ($next >= $total) \App\Support\FeeReminders::done();

        return response()->json(['ok' => true, 'owing' => $owing, 'sent' => $sent, 'held' => $held, 'next' => $next, 'total' => $total, 'done' => $next >= $total]);
    }

    /** Copy a term's fees (with their items) to the next term, to adjust whatever changed. Copying again adds nothing. */
    public function copyTerm(Request $req)
    {
        $d = $req->validate(['year' => ['required', 'regex:/^\d{4}-\d{4}$/'], 'term' => 'required|in:1,2,3']);
        $start = (int) substr($d['year'], 0, 4);
        [$year, $term] = (int) $d['term'] < 3 ? [$d['year'], (int) $d['term'] + 1] : [($start + 1).'-'.($start + 2), 1];
        $created = $skipped = 0;
        DB::transaction(function () use ($d, $year, $term, &$created, &$skipped) {
            // A class already set up for that term keeps its fees, whatever they are called: a copy would bill it twice.
            $key = function ($p) { return $p->my_class_id.'|'.$p->student_category; };
            $there = Payment::where(['year' => $year, 'term' => $term])->get()->map($key)->flip();
            foreach (Payment::where(['year' => $d['year'], 'term' => $d['term']])->where('student_category', '!=', 'opening')->with('items')->get() as $p) {
                if ($there->has($key($p))) {
                    $skipped++;
                    continue;
                }
                $copy = $p->replicate();
                $copy->fill(['year' => $year, 'term' => $term, 'ref_no' => Pay::genRefCode()])->save();
                foreach ($p->items as $i) {
                    $copy->items()->create(['name' => $i->name, 'amount' => $i->amount, 'sort' => $i->sort]);
                }
                $created++;
            }
        });

        return response()->json(['ok' => true, 'msg' => "{$created} fees copied".($skipped ? ", {$skipped} already there" : '').'.', 'year' => $year, 'term' => $term]);
    }

    /** The director approves next term's fees (Fee setup): the bills go out on the term's last day. */
    public function nextBills(Request $req)
    {
        if (!Qs::userIsTeamAdmin()) return Qs::json(__('msg.denied'), false);
        \App\Support\NextBills::approve($req->input('approve') === '1');

        return Qs::json($req->input('approve') === '1' ? 'Approved.' : 'Approval cancelled.', true);
    }

    public function receipts($pr_id)
    {
        if(!$pr_id) {return Qs::goWithDanger();}

        try {
             $d['pr'] = $pr = $this->pay->getRecord(['id' => $pr_id])->with('receipt')->first();
        } catch (ModelNotFoundException $ex) {
            return back()->with('flash_danger', __('msg.rnf'));
        }
        $d['receipts'] = $pr->receipt;
        $d['payment'] = $pr->payment;
        $d['sr'] = $this->student->findByUserId($pr->student_id)->first();
        $d['s'] = Setting::all()->flatMap(function($s){
            return [$s->type => $s->description];
        });

        return view('pages.support_team.payments.receipt', $d);
    }

    public function pdf_receipts($pr_id)
    {
        if(!$pr_id) {return Qs::goWithDanger();}

        try {
            $d['pr'] = $pr = $this->pay->getRecord(['id' => $pr_id])->with('receipt')->first();
        } catch (ModelNotFoundException $ex) {
            return back()->with('flash_danger', __('msg.rnf'));
        }
        $d['receipts'] = $pr->receipt;
        $d['payment'] = $pr->payment;
        $d['sr'] = $sr =$this->student->findByUserId($pr->student_id)->first();
        $d['s'] = Setting::all()->flatMap(function($s){
            return [$s->type => $s->description];
        });

        $pdf_name = 'Receipt_'.$pr->ref_no;

        return PDF::loadView('pages.support_team.payments.receipt', $d)->download($pdf_name);

        //return $this->downloadReceipt('pages.support_team.payments.receipt', $d, $pdf_name);
    }

    protected function downloadReceipt($page, $data, $name = NULL){
        $path = 'receipts/file.html';
        $disk = Storage::disk('local');
        $disk->put($path, view($page, $data) );
        $html = $disk->get($path);
        return PDF::loadHTML($html)->download($name);
    }

    public function pay_now(Request $req, $pr_id)
    {
        // One payment on a bill at a time: the bill is held until this one is recorded, so two saved together both count.
        $done = \DB::transaction(function () use ($req, $pr_id) { return $this->recordPayment($req, $pr_id); });
        if (!is_array($done)) return $done;
        [$pr, $receipt] = $done;
        // ClearEnroll gets the student's new balance (after the page has answered).
        \App\Support\ClearEnroll::studentChanged((int) $pr->student_id, \App\Support\Money::r($req->amt_paid), 'SF-'.str_pad($receipt->id, 6, '0', STR_PAD_LEFT));
        return response()->json(['ok' => true, 'msg' => __('msg.update_ok'), 'receipt' => ReceiptController::urls('school', $receipt->id), 'sent' => ReceiptController::autoSend('school', $receipt->id)]);
    }

    /** Returns [bill, receipt], or the response that refuses the payment. */
    protected function recordPayment(Request $req, $pr_id)
    {
        $pr = \App\Models\PaymentRecord::lockForUpdate()->findOrFail($pr_id);
        $payment = $this->pay->find($pr->payment_id);
        // A payment is at least 0.01 (cedis and pesewas) and no more than what is still owed on the bill.
        $owedOn = function () use ($pr) { return Money::r(max($pr->billAmount() - $pr->discount - $pr->amt_paid, 0)); };
        $owed = $owedOn();
        if ($owed > 0 && \App\Support\Fees::justRecorded('receipts', 'pr_id', (int) $pr->id, $req)) {
            return response()->json(['message' => \App\Support\Fees::JUST_RECORDED, 'errors' => ['amt_paid' => [\App\Support\Fees::JUST_RECORDED]]], 422);
        }
        // Paid by the early payment date and completing the reduced school fees: the discount comes off first
        // (undone with everything else when the payment is refused below).
        if ($owed > 0 && $payment->term && is_numeric($req->amt_paid) && strtotime($req->input('paid_on') ?: 'today') !== false
            && \App\Support\EarlyPayment::award((int) $pr->student_id, $pr->year, (int) $payment->term, Money::r($req->amt_paid), \Carbon\Carbon::parse($req->input('paid_on') ?: 'today'))) {
            $pr->refresh();
            $owed = $owedOn();
        }
        $this->validate($req, [
            'amt_paid' => 'required|'.Money::rule().'|min:0.01|max:'.max($owed, 0.01),
            'method' => 'nullable|in:'.implode(',', Fees::METHODS),
            'reference' => 'nullable|string|max:100',
            'paid_on' => 'nullable|date|before_or_equal:today',
        ], ['paid_on.before_or_equal' => 'The date paid cannot be in the future.', 'amt_paid.max' => 'Only '.Money::fmt($owed).' is owed on this bill.', 'amt_paid.regex' => 'Enter the amount with at most 2 decimals, e.g. 100.50.'], ['amt_paid' => 'Amount Paid']);
        if ($owed <= 0) {
            return response()->json(['message' => 'This bill is already fully paid.', 'errors' => ['amt_paid' => ['This bill is already fully paid.']]], 422);
        }
        $d['amt_paid'] = $amt_p = Money::r($pr->amt_paid + $req->amt_paid);
        // Amount owed is the fee less the student's tuition discount.
        $d['balance'] = $bal = Money::r($pr->billAmount() - $pr->discount - $amt_p);
        $d['paid'] = $bal <= 0 ? 1 : 0;

        $this->pay->updateRecord($pr_id, $d);

        $d2['amt_paid'] = Money::r($req->amt_paid);
        $d2['balance'] = $bal;
        $d2['pr_id'] = $pr_id;
        $d2['year'] = $pr->year;
        $d2['method'] = $req->input('method') ?: 'Cash';
        $d2['reference'] = $req->input('reference') ?: null;
        $d2['paid_on'] = $req->input('paid_on') ?: null;

        return [$pr, $this->pay->createReceipt($d2)];
    }

    public function manage($class_id = NULL)
    {
        $d['my_classes'] = $this->my_class->all();
        $d['selected'] = false;

        if($class_id){
            $d['students'] = $st = $this->student->getRecord(['my_class_id' => $class_id])->get()->sortBy('user.name');
            if($st->count() < 1){
                return Qs::goWithDanger('payments.manage');
            }
            $d['selected'] = true;
            $d['my_class_id'] = $class_id;
        }

        return Ui::render('Payments/Manage', function () use ($d, $class_id) {
            $students = [];
            if ($class_id) {
                // Per-student totals for the current session, in one grouped query.
                // By term too, for the Term filter (a fee or service without a term counts as Term 1).
                $schoolByTerm = DB::table('payment_records as pr')
                    ->join('payments as p', 'p.id', '=', 'pr.payment_id')
                    ->where('pr.year', $this->year)
                    ->whereIn('pr.student_id', $d['students']->pluck('user_id'))
                    ->groupBy('pr.student_id', DB::raw('coalesce(p.term, 1)'))
                    ->select('pr.student_id', DB::raw('coalesce(p.term, 1) as term'), DB::raw('sum(coalesce(pr.amount, p.amount) - pr.discount) as amount'), DB::raw('sum(coalesce(pr.amt_paid,0)) as paid'), DB::raw('count(*) as items'))
                    ->get()->groupBy('student_id');
                $optionalByTerm = OptionalFeeCharge::where('year', $this->year)
                    ->whereIn('student_id', $d['students']->pluck('user_id'))
                    ->get(['student_id', 'group', 'term', 'year', 'created_at', 'amount', 'amt_paid'])
                    ->groupBy('student_id');
                $sum = function ($rows, $k) { return Money::r(collect($rows)->sum($k)); };
                $totals = $schoolByTerm->map(function ($g) use ($sum) { return (object) ['amount' => $sum($g, 'amount'), 'paid' => $sum($g, 'paid'), 'items' => $sum($g, 'items')]; });
                $optional = $optionalByTerm->map(function ($g) use ($sum) { return (object) ['amount' => $sum($g, 'amount'), 'paid' => $sum($g, 'amt_paid')]; });

                $students = $d['students']->map(function ($s) use ($totals, $optional, $schoolByTerm, $optionalByTerm) {
                    $terms = [];
                    foreach ($schoolByTerm[$s->user_id] ?? [] as $r) {
                        $terms[(int) $r->term] = ['amount' => Money::r($r->amount), 'paid' => Money::r($r->paid), 'items' => (int) $r->items, 'oAmount' => 0.0, 'oPaid' => 0.0];
                    }
                    foreach ($optionalByTerm[$s->user_id] ?? [] as $c) {
                        $t = Fees::chargeTerm($c);
                        $terms[$t] = $terms[$t] ?? ['amount' => 0.0, 'paid' => 0.0, 'items' => 0, 'oAmount' => 0.0, 'oPaid' => 0.0];
                        $terms[$t]['oAmount'] = Money::r($terms[$t]['oAmount'] + $c->amount);
                        $terms[$t]['oPaid'] = Money::r($terms[$t]['oPaid'] + $c->amt_paid);
                    }
                    $t = $totals[$s->user_id] ?? null;
                    $amount = $t ? \App\Support\Money::r($t->amount) : 0;
                    $paid = $t ? Money::r($t->paid) : 0;
                    $o = $optional[$s->user_id] ?? null;
                    $oAmount = $o ? \App\Support\Money::r($o->amount) : 0;
                    $oPaid = $o ? Money::r($o->paid) : 0;

                    return [
                        'id' => Qs::hash($s->user_id),
                        'name' => $s->user->name,
                        'photo' => $s->user->photo,
                        'adm_no' => $s->adm_no,
                        'section' => optional($s->section)->name,
                        'amount' => $amount,
                        'paid' => $paid,
                        'balance' => max($amount - $paid, 0),
                        'items' => $t ? (int) $t->items : 0,
                        'terms' => (object) $terms,
                        'optional' => ['amount' => $oAmount, 'paid' => $oPaid, 'balance' => max($oAmount - $oPaid, 0)],
                        'invoice_url' => route('payments.invoice', [Qs::hash($s->user_id), $this->year]),
                        'all_url' => route('payments.invoice', Qs::hash($s->user_id)),
                    ];
                })->values();
            }

            return [
                'session' => $this->year,
                'currentTerm' => Fees::termNow($this->year),
                'classId' => $class_id ? (int) $class_id : null,
                'classes' => ClassOrder::sort($this->my_class->all())->map(function ($c) {
                    return ['id' => $c->id, 'name' => $c->name];
                })->values(),
                'students' => $students,
                'urls' => ['select' => route('payments.select_class'), 'sendInvoices' => $class_id ? route('payments.send_class_invoices', $class_id) : null, 'sendAll' => route('payments.send_all_bills'), 'reminders' => route('payments.fee_reminders')],
            ];
        }, 'pages.support_team.payments.manage', $d);
    }

    protected function feeSetupProps(?string $year): array
    {
        $payments = $year ? $this->pay->getPayment(['year' => $year])->with('items')->get() : collect();

        // How many student records each fee has, and what has been collected against it.
        // Each student's own amount where one is set (per-student bills), else the fee's amount.
        $usage = DB::table('payment_records as pr')->join('payments as p', 'p.id', '=', 'pr.payment_id')->whereIn('pr.payment_id', $payments->pluck('id'))
            ->groupBy('pr.payment_id')
            ->select('pr.payment_id', DB::raw('count(*) as records'), DB::raw('sum(coalesce(pr.amt_paid,0)) as collected'), DB::raw('sum(coalesce(pr.discount,0)) as discount'), DB::raw('sum(coalesce(pr.amount, p.amount)) as billed'))
            ->get()->keyBy('payment_id');

        return [
            'year' => $year,
            'session' => $this->year,
            'currentTerm' => Fees::termNow($year ?: $this->year),
            'approval' => Qs::userIsTeamAdmin() ? \App\Support\NextBills::status() : null,
            'years' => $this->pay->getPaymentYears()->pluck('year')->sort()->reverse()->values(),
            'payments' => $payments->map(function ($p) use ($usage) {
                $u = $usage[$p->id] ?? null;
                return [
                    'id' => $p->id,
                    'title' => $p->title,
                    'amount' => \App\Support\Money::r($p->amount),
                    'ref_no' => $p->ref_no,
                    'class' => optional($p->my_class)->name,
                    'class_id' => $p->my_class_id,
                    'category' => $p->student_category ?: 'all',
                    'term' => $p->term ? (int) $p->term : null,
                    'items' => $p->items->map(function ($i) { return ['name' => $i->name, 'amount' => Money::r($i->amount)]; })->values(),
                    'method' => ucwords($p->method),
                    'description' => $p->description,
                    'records' => $u ? (int) $u->records : 0,
                    'collected' => $u ? Money::r($u->collected) : 0,
                    'expected' => $u ? Money::r($u->billed) - Money::r($u->discount) : 0,
                    'urls' => [
                        'edit' => route('payments.edit', $p->id),
                        'duplicate' => route('payments.create', ['from' => Qs::hash($p->id)]),
                        'destroy' => route('payments.destroy', $p->id),
                    ],
                ];
            })->values(),
            'categories' => Payment::LABELS,
            'urls' => [
                'config' => route('finance.config'),
                'create' => route('payments.create'),
                'copyTerm' => route('payments.copy_term'),
                'approve' => route('payments.next_bills'),
                'year' => route('payments.show', ':year'),
                'manage' => route('payments.manage'),
            ],
        ];
    }

    protected function categoryOptions(): array
    {
        return collect(Payment::CATEGORIES)->map(function ($label, $value) { return ['value' => $value, 'label' => $label]; })->values()->all();
    }

    public function select_class(Request $req)
    {
        $this->validate($req, [
            'my_class_id' => 'required|exists:my_classes,id'
        ], [], ['my_class_id' => 'Class']);

        $wh['my_class_id'] = $class_id = $req->my_class_id;

        $pay1 = $this->pay->getPayment(['my_class_id' => $class_id, 'year' => $this->year])->get();
        $pay2 = $this->pay->getGeneralPayment(['year' => $this->year])->get();
        $payments = $pay2->count() ? $pay1->merge($pay2) : $pay1;
        $students = $this->student->getRecord($wh)->get();

        if($payments->count() && $students->count()){
            foreach($payments as $p){
                foreach($students as $st){
                    // New-student / continuing-student fees only go to that group.
                    // Later terms are billed when they start.
                    // A student marked "not billed" (e.g. the owner's children) is never billed.
                    if ($st->not_billed || !Fees::appliesTo($p, $st, $this->year) || !Fees::isDue($p, $this->year)) {
                        continue;
                    }
                    $pr['student_id'] = $st->user_id;
                    $pr['payment_id'] = $p->id;
                    $pr['year'] = $this->year;
                    $rec = $this->pay->createRecord($pr);
                    $rec->ref_no ?: $rec->update(['ref_no' => mt_rand(100000, 99999999)]);

                }
            }
            foreach ($students as $st) {
                Fees::applyDiscount($st, $this->year);
            }
        }

        return Qs::goToRoute(['payments.manage', $class_id]);
    }

    public function store(PaymentCreate $req)
    {
        if ($err = $this->itemsError($req, null)) return Qs::json($err, false);
        $data = $req->except(['items']);
        $data['year'] = $this->year;
        $data['ref_no'] = Pay::genRefCode();
        $data['student_category'] = $req->student_category ?: 'all';
        $data['term'] = $req->term ?: null;
        $payment = $this->pay->create($data);

        if ($req->filled('items')) {
            Fees::syncItems($payment, (array) json_decode($req->items, true));
        }

        return Qs::jsonStoreOk();
    }

    public function edit($id)
    {
        $d['payment'] = $pay = $this->pay->find($id);
        if (is_null($pay)) {
            return Qs::goWithDanger('payments.index');
        }

        return Ui::render('Payments/Form', function () use ($pay) {
            return [
                'mode' => 'edit',
                'session' => $pay->year,
                'categories' => $this->categoryOptions(),
                'feeItems' => \App\Support\Lists::get('fee_items'),
                'classes' => ClassOrder::sort($this->my_class->all())->map(function ($c) { return ['id' => $c->id, 'name' => $c->name]; })->values(),
                'payment' => [
                    'title' => $pay->title,
                    'amount' => \App\Support\Money::r($pay->amount),
                    'student_category' => $pay->student_category ?: 'all',
                    'term' => $pay->term,
                    'items' => $pay->items->map(function ($i) { return ['name' => $i->name, 'amount' => Money::r($i->amount)]; })->values(),
                    'class' => optional($pay->my_class)->name,
                    'my_class_id' => (string) ($pay->my_class_id ?? ''),
                    // The class can be changed until a student is billed this fee.
                    'class_locked' => \App\Models\PaymentRecord::where('payment_id', $pay->id)->exists(),
                    'method' => ucwords($pay->method),
                    'description' => $pay->description,
                    'ref_no' => $pay->ref_no,
                ],
                'urls' => ['submit' => route('payments.update', $pay->id), 'index' => route('payments.show', $pay->year)],
            ];
        }, 'pages.support_team.payments.edit', $d);
    }

    /** Breakdown items come from Dropdown lists (Fee breakdown items); names already on this fee may stay. */
    protected function itemsError(Request $req, ?int $paymentId): ?string
    {
        if (!$req->filled('items')) return null;
        $allowed = array_map('mb_strtolower', \App\Support\Lists::get('fee_items'));
        $have = $paymentId ? \App\Models\PaymentItem::where('payment_id', $paymentId)->pluck('name')->map(function ($n) { return mb_strtolower($n); })->all() : [];
        foreach ((array) json_decode((string) $req->items, true) as $i) {
            $n = mb_strtolower(trim((string) ($i['name'] ?? '')));
            if ($n !== '' && !in_array($n, $allowed, true) && !in_array($n, $have, true)) return 'Choose each item from the list.';
        }
        return null;
    }

    public function update(PaymentUpdate $req, $id)
    {
        if ($err = $this->itemsError($req, (int) $id)) return Qs::json($err, false);
        $data = $req->except(['items', 'my_class_id']);
        if ($req->has('my_class_id')) {
            $pay = $this->pay->find($id);
            $cls = $req->my_class_id ? (int) $req->my_class_id : null;
            if ($cls !== ($pay->my_class_id ? (int) $pay->my_class_id : null)) {
                if (\App\Models\PaymentRecord::where('payment_id', $id)->exists()) {
                    return Qs::json('Students have already been billed this fee, so its class cannot be changed.', false);
                }
                if ($cls && !\App\Models\MyClass::whereKey($cls)->exists()) return Qs::json('Choose a class.', false);
                $data['my_class_id'] = $cls;
            }
        }
        if ($req->has('student_category')) {
            $data['student_category'] = $req->student_category ?: 'all';
        }
        if ($req->has('term')) {
            $data['term'] = $req->term ?: null;
            // A fee's term is fixed once students are billed it (their bills belong to that term).
            $old = $this->pay->find($id)->term;
            if ((string) $old !== (string) $data['term'] && \App\Models\PaymentRecord::where('payment_id', $id)->exists()) {
                return Qs::json('Students have already been billed this fee, so its term cannot be changed. Duplicate it for another term.', false);
            }
        }
        $this->pay->update($id, $data);

        if ($req->has('items')) {
            Fees::syncItems($this->pay->find($id), (array) json_decode((string) $req->items, true));
        }

        return Qs::jsonUpdateOk();
    }

    public function destroy($id)
    {
        if (!Qs::userIsSuperAdmin() && \App\Models\PaymentRecord::where('payment_id', $id)->exists()) {
            return back()->with('flash_danger', 'Students have been billed this fee: only the super admin can delete it.');
        }
        // Deleting a fee takes its bills and receipts with it, so one with payments is kept.
        if (\App\Models\PaymentRecord::where('payment_id', $id)->where('amt_paid', '>', 0)->exists()
            || \DB::table('receipts as r')->join('payment_records as p', 'p.id', '=', 'r.pr_id')->where('p.payment_id', $id)->exists()) {
            return back()->with('flash_danger', 'Payments have been made on this fee, so it cannot be deleted.');
        }
        $this->pay->find($id)->delete();

        return Qs::deleteOk('payments.index');
    }

    /**
     * Reverse every payment on a bill (administrators only, with a reason). The receipts are kept in
     * the finance audit trail with who reversed them and why; the bill returns to unpaid.
     */
    /** Cancel a bill raised for a student (accountant or super admin). Kept in the audit trail and the activity log. */
    public function cancelBill(Request $req, $kind, $id)
    {
        if (!\App\Support\BillCancel::allowed()) return Qs::json(__('msg.denied'), false);
        $reason = trim((string) $req->input('reason'));
        if (mb_strlen($reason) < 5) return Qs::json('Give a reason for cancelling this bill (at least 5 characters).', false);
        // A student who has exited: the director approves the cancellation (switch exited_bill_cancel_director).
        if (\App\Support\BillCancel::needsDirector($kind, (int) $id)) {
            [$ok, $msg] = \App\Support\BillCancel::request($kind, (int) $id, $reason);

            return Qs::json($msg, $ok);
        }
        [$ok, $msg, $bill] = $kind === 'school'
            ? \App\Support\BillCancel::school(\App\Models\PaymentRecord::findOrFail($id), $reason)
            : \App\Support\BillCancel::charge(\App\Models\OptionalFeeCharge::findOrFail($id), $reason);
        if ($bill) $req->merge(['bill' => $bill]);   // the bill is gone; the activity log keeps what it was

        return Qs::json($msg, $ok);
    }

    /** Write off what is still owed on a bill with payments on it; the payments stay. */
    public function writeOff(Request $req, $kind, $id)
    {
        if (!\App\Support\BillCancel::allowed()) return Qs::json(__('msg.denied'), false);
        $reason = trim((string) $req->input('reason'));
        if (mb_strlen($reason) < 5) return Qs::json('Give a reason for writing off this balance (at least 5 characters).', false);
        $id = (int) $id;
        [$ok, $msg] = \App\Support\BillCancel::needsDirector($kind, $id)
            ? \App\Support\BillCancel::request($kind, $id, $reason, true)
            : \App\Support\BillCancel::writeOff($kind, $id, $reason);

        return Qs::json($msg, $ok);
    }

    public function reset_record(Request $req, $id)
    {
        if (!Qs::userIsSuperAdmin()) {
            return Qs::json('Only the super admin can reverse payments.', false);
        }
        $reason = trim((string) $req->input('reason'));
        if (mb_strlen($reason) < 5) {
            return Qs::json('Give a reason for reversing these payments (at least 5 characters).', false);
        }
        $total = \App\Support\FinanceLog::voidSchoolBill(\App\Models\PaymentRecord::findOrFail($id), $reason);

        return Qs::json(\App\Support\Money::fmt($total).' reversed. The receipts are kept in the audit trail.');
    }
}
