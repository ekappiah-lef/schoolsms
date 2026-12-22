<?php

namespace App\Http\Controllers\SupportTeam;

use App\Helpers\Qs;
use App\Http\Controllers\Controller;
use App\Models\FeeDiscount;
use App\Models\OptionalFeeCharge;
use App\Models\StudentRecord;
use App\Support\Fees;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/** The accountant's page for one student: discount, and feeding, bus or extra-curricular for next term or this term. */
class AssignServicesController extends Controller
{
    public function __construct()
    {
        $this->middleware('teamAccount');
    }

    public function index(Request $req)
    {
        $year = Qs::getCurrentSession();
        $id = (int) Qs::decodeHash((string) $req->query('student'));
        $sr = $id ? StudentRecord::where(['user_id' => $id, 'grad' => 0])->with(['user', 'my_class', 'section'])->first() : null;

        return Inertia::render('Finance/AssignServices', [
            'session' => $year,
            'students' => DB::table('student_records as sr')->join('users as u', 'u.id', '=', 'sr.user_id')
                ->leftJoin('my_classes as c', 'c.id', '=', 'sr.my_class_id')->leftJoin('sections as s', 's.id', '=', 'sr.section_id')
                ->where('sr.grad', 0)->orderBy('u.name')->get(['sr.user_id', 'u.name', 'sr.adm_no', 'c.name as class', 's.name as section'])
                ->map(function ($s) { return ['value' => Qs::hash($s->user_id), 'label' => $s->name, 'hint' => trim(($s->class ?? '').' '.($s->section ?? '')).($s->adm_no ? ' · '.$s->adm_no : '')]; })->values(),
            'student' => $sr ? [
                'id' => Qs::hash($sr->user_id),
                'name' => $sr->user->name,
                'class' => trim(optional($sr->my_class)->name.' '.optional($sr->section)->name),
                'class_id' => $sr->my_class_id,
                'services' => Fees::selectionFor($sr->user_id, $year),
                'next_services' => Fees::nextServices($sr, $year),
                // What each term's bill has: a one-time discount belongs to one term, a standing one to both.
                'discount' => (string) ($sr->fee_discount_id ?: optional(Fees::onceGiven((int) $sr->user_id, $year))->once_discount_id ?: ''),
                'next_discount' => (string) ($sr->fee_discount_id ?: $sr->next_discount_id ?: ''),
                'staff_child' => (bool) $sr->staff_child,
                'invoice' => route('payments.invoice', Qs::hash($sr->user_id)),
            ] : null,
            'catalogue' => Fees::catalogue(),
            'discounts' => Fees::discountOptions(),
            'direct' => ['year' => $year, 'term' => Fees::termNow($year), 'years' => $this->directYears($year)],
            'schoolFees' => $sr ? $this->schoolFeesFor($sr, $year) : [],
            'urls' => ['self' => route('finance.assign'), 'save' => route('finance.assign.save'), 'direct' => route('finance.assign.direct'), 'schoolFee' => route('finance.assign.school_fee')],
        ]);
    }

    /** This school year and the three before it. */
    protected function directYears(string $year): array
    {
        $start = (int) substr($year, 0, 4);

        return array_map(function ($i) use ($start) { return ($start - $i).'-'.($start - $i + 1); }, [0, 1, 2, 3]);
    }

    /** Every direct bill; the accountant or super admin can cancel one while nothing is paid on it (kept in the audit trail). */
    public function directBills()
    {
        return Inertia::render('Finance/DirectBills', [
            'bills' => DB::table('optional_fee_charges as c')->join('users as u', 'u.id', '=', 'c.student_id')
                ->where('c.group', 'direct')->orderByDesc('c.id')
                ->get(['c.id', 'c.label', 'c.year', 'c.term', 'c.amount', 'c.amt_paid', 'c.created_at', 'u.name'])
                ->map(function ($c) {
                    return ['id' => $c->id, 'student' => $c->name, 'label' => $c->label, 'year' => $c->year, 'term' => (int) $c->term, 'amount' => (float) $c->amount, 'paid' => (float) $c->amt_paid, 'date' => $c->created_at,
                        'remove' => \App\Support\BillCancel::allowed() && (float) $c->amt_paid <= 0 ? route('finance.assign.direct.remove', $c->id) : null];
                }),
        ]);
    }

    /** Bill direct: one amount for one student for the term it belongs to (e.g. arrears the migration missed). */
    public function direct(Request $req)
    {
        $current = Qs::getCurrentSession();
        $d = $req->validate(['label' => 'required|string|max:120', 'amount' => 'required|numeric|min:0.01|max:1000000', 'year' => 'required|in:'.implode(',', $this->directYears($current)), 'term' => 'required|in:1,2,3'], [], ['label' => 'Reason']);
        if ($d['year'] === $current && (int) $d['term'] > Fees::termNow($current)) return Qs::json('That term has not started yet.', false);
        $sr = StudentRecord::where(['user_id' => (int) Qs::decodeHash((string) $req->input('student')), 'grad' => 0])->first();
        if (!$sr) return Qs::json('Choose a student.', false);
        OptionalFeeCharge::create(['student_id' => $sr->user_id, 'year' => $d['year'], 'term' => (int) $d['term'], 'group' => 'direct',
            'label' => trim($d['label']), 'amount' => \App\Support\Money::r($d['amount']), 'amt_paid' => 0]);
        \App\Support\ClearEnroll::studentChanged((int) $sr->user_id);

        return Qs::json('Billed.', true);
    }

    /** The school fees of the student's class this year, and whether each is billed to them (a cancelled one can be billed again). */
    protected function schoolFeesFor(StudentRecord $sr, string $year): array
    {
        return \App\Models\Payment::where('year', $year)->where(function ($q) use ($sr) { $q->where('my_class_id', $sr->my_class_id)->orWhereNull('my_class_id'); })
            ->where('student_category', '!=', 'opening')->orderBy('term')->orderBy('title')->get()
            ->map(function ($p) use ($sr) {
                return ['id' => (string) $p->id, 'title' => $p->title.($p->term ? ' · Term '.$p->term : ''), 'amount' => (float) $p->amount,
                    'billed' => \App\Models\PaymentRecord::where(['student_id' => $sr->user_id, 'payment_id' => $p->id, 'year' => $p->year])->exists()];
            })->values()->all();
    }

    /**
     * Bill a school fee to a student by hand (e.g. after cancelling one billed wrongly): the amount and discount
     * as entered, kept as set (not recalculated from the fee). Payments are then recorded as usual.
     */
    public function schoolFee(Request $req)
    {
        $d = $req->validate(['payment_id' => 'required|integer', 'amount' => 'required|numeric|min:0.01|max:1000000', 'discount' => 'nullable|numeric|min:0|max:1000000'],
            [], ['payment_id' => 'School fee']);
        $sr = StudentRecord::where(['user_id' => (int) Qs::decodeHash((string) $req->input('student')), 'grad' => 0])->first();
        if (!$sr) return Qs::json('Choose a student.', false);
        $year = Qs::getCurrentSession();
        $p = \App\Models\Payment::where('year', $year)->where('student_category', '!=', 'opening')
            ->where(function ($q) use ($sr) { $q->where('my_class_id', $sr->my_class_id)->orWhereNull('my_class_id'); })->find((int) $d['payment_id']);
        if (!$p) return Qs::json('Choose one of the class\'s school fees.', false);
        if (\App\Models\PaymentRecord::where(['student_id' => $sr->user_id, 'payment_id' => $p->id, 'year' => $year])->exists()) {
            return Qs::json('This school fee is already billed to the student. Cancel it first to bill it again.', false);
        }
        $amount = \App\Support\Money::r($d['amount']);
        $discount = min(\App\Support\Money::r($d['discount'] ?? 0), $amount);
        DB::transaction(function () use ($sr, $p, $year, $amount, $discount) {
            DB::table('cancelled_bills')->where(['student_id' => $sr->user_id, 'payment_id' => $p->id, 'year' => $year])->delete();
            \App\Models\PaymentRecord::create(['student_id' => $sr->user_id, 'payment_id' => $p->id, 'year' => $year, 'ref_no' => mt_rand(100000, 99999999),
                'amount' => $amount, 'discount' => $discount, 'discount_fixed' => true, 'amt_paid' => 0, 'balance' => $amount - $discount, 'paid' => $amount - $discount <= 0 ? 1 : 0]);
        });
        \App\Support\BillCancel::forget();
        \App\Support\ClearEnroll::studentChanged((int) $sr->user_id);

        return Qs::json('Billed '.$p->title.' to '.optional($sr->user)->name.'.', true);
    }

    /** A direct bill entered by mistake: removed only while nothing has been paid on it. */
    public function removeDirect(Request $req, $charge)
    {
        if (!\App\Support\BillCancel::allowed()) return Qs::json(__('msg.denied'), false);
        $c = OptionalFeeCharge::where('group', 'direct')->find((int) $charge);
        if (!$c) return Qs::json(__('msg.rnf'), false);
        $reason = trim((string) $req->input('reason')) ?: 'Direct bill removed';
        [$ok, $msg, $bill] = \App\Support\BillCancel::charge($c, $reason);
        if ($bill) $req->merge(['bill' => $bill]);

        return Qs::json($ok ? 'Removed.' : $msg, $ok);
    }

    public function save(Request $req)
    {
        $id = (int) Qs::decodeHash((string) $req->input('student'));
        $sr = StudentRecord::where(['user_id' => $id, 'grad' => 0])->first();
        if (!$sr) return Qs::json('Choose a student.', false);
        $sel = (array) json_decode((string) $req->input('services'), true);
        unset($sel['sales']);
        if (!empty($sel['bus_direction']) && empty($sel['bus_route_id'])) return Qs::json('Choose the bus location, or set the bus to “No bus”.', false);

        $year = Qs::getCurrentSession();
        // One Discount box: a "next term only" type (e.g. 5% early payment) is kept apart from the standing one.
        $picked = FeeDiscount::find((int) $req->input('discount'));
        $standing = $sr->fee_discount_id;
        $once = $sr->next_discount_id;
        $thisTerm = $req->input('term') === 'current';
        $note = null;
        if ($picked && $picked->next_term_only && $thisTerm) {
            // This term: it comes off the bill now.
            [$ok, $note] = Fees::giveOnce($sr, $picked, $year);
            if (!$ok) return Qs::json($note, false);
            $once = $sr->fresh()->next_discount_id;
        } elseif ($picked && $picked->next_term_only) $once = $picked->id;
        elseif ($picked) $standing = $picked->id;
        elseif ($standing) $standing = null;
        elseif ($thisTerm) $note = Fees::takeBackOnce($sr, $year);
        else $once = null;
        [$standing, $staffChild] = Fees::staffChoice($req->boolean('staff_child'), $standing, (bool) $sr->staff_child);
        $previous = $sr->fee_discount_id;
        $discountChanged = (int) $previous !== (int) $standing;
        $sr->update(['fee_discount_id' => $standing, 'next_discount_id' => $once, 'staff_child' => $staffChild]);
        // Saved for next term: this term's bills keep the discount they have.
        if ($discountChanged) $req->input('term') === 'current' ? Fees::changeDiscount($sr->fresh(), $previous, $year) : Fees::changeDiscountNextTerm($sr->fresh(), $year);

        // Next term: this term's services and bills stay as they are. This term: billed now.
        $kept = [];
        if ($req->input('term') === 'current') {
            $kept = Fees::syncOptional($sr->user_id, $year, $sel);
            $sr->update(['next_services' => null]);
        } else {
            Fees::planServices($sr, $year, $sel);
        }
        if ($discountChanged || $req->input('term') === 'current') \App\Support\ClearEnroll::studentChanged((int) $sr->user_id);

        return Qs::json('Saved.'.($note ? ' '.$note : '').($kept ? ' Stopped from next term (this term stays billed): '.implode(', ', $kept).'.' : ''), true);
    }
}
