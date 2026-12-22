<?php

namespace App\Support;

use App\Helpers\Qs;
use App\Models\BusRoute;
use App\Models\FeeDiscount;
use App\Models\FeeOption;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\OptionalFeeCharge;
use App\Models\Payment;
use App\Models\PaymentRecord;
use App\Models\StudentRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * School fees (itemised, billed by class and new/continuing category) and
 * additional fees (feeding, bus, extra-curricular, books) for one student.
 *
 * School fees keep using the existing payments / payment_records / receipts
 * tables, so the pay, reset and receipt screens are unchanged.
 */
class Fees
{
    /** How a payment was made (shown on receipts and the finance dashboard). */
    const METHODS = ['Cash', 'Mobile payment', 'Bank transfer', 'Cheque'];

    const JUST_RECORDED = 'This payment was just recorded.';

    /** The same amount, method and reference saved on this bill in the last few seconds (a double click). */
    public static function justRecorded(string $table, string $column, int $id, \Illuminate\Http\Request $req): bool
    {
        return DB::table($table)->where($column, $id)->where('amt_paid', Money::r($req->amt_paid))->where('method', $req->input('method') ?: 'Cash')
            ->where('reference', $req->input('reference') ?: null)->where('created_at', '>=', now()->subSeconds(10))->exists();
    }

    /** "new" when the student joined in the given session, otherwise "old". */
    public static function categoryFor(StudentRecord $sr, string $year, ?int $term = null): string
    {
        if (!$sr->admitted_session || $sr->admitted_session !== $year) return 'old';

        return ($term ?: self::termNow($year)) === ((int) $sr->admitted_term ?: 1) ? 'new' : 'old';
    }

    /** Fees for the student's class (or all classes) that apply to their category. */
    public static function paymentsFor(StudentRecord $sr, string $year): Collection
    {
        return Payment::where('year', $year)
            ->where(function ($q) use ($sr) {
                $q->where('my_class_id', $sr->my_class_id)->orWhereNull('my_class_id');
            })
            ->whereIn('student_category', ['all', 'old', 'new'])
            ->get()
            ->filter(function ($p) use ($sr, $year) { return self::appliesTo($p, $sr, $year); })
            ->values();
    }

    /**
     * A graduate's discount moves to their youngest brother or sister still in school who has none
     * (schools with the discount_to_youngest_sibling switch). Returns the sibling who got it, if any.
     */
    public static function passDiscountToSibling(StudentRecord $graduate): ?StudentRecord
    {
        if (!$graduate->fee_discount_id || !$graduate->my_parent_id) return null;
        $sibling = StudentRecord::where('my_parent_id', $graduate->my_parent_id)->where('id', '!=', $graduate->id)
            ->where('grad', 0)->whereNull('fee_discount_id')->with('user')->get()
            ->sortByDesc(function ($s) { return [optional($s->user)->dob ?: '0000-00-00', $s->id]; })->first();
        if (!$sibling) return null;

        $sibling->update(['fee_discount_id' => $graduate->fee_discount_id]);
        DB::table('student_records')->where('id', $graduate->id)->update(['fee_discount_id' => null]);
        self::applyDiscount($sibling->fresh(), Qs::getCurrentSession());

        return $sibling;
    }

    /** Whether a fee should be billed to the student (used by the class billing action). */
    public static function appliesTo(Payment $p, StudentRecord $sr, string $year): bool
    {
        $category = $p->student_category ?: 'all';
        if (!in_array($category, ['all', 'old', 'new'], true)) return false;
        if (BillCancel::isCancelled((int) $sr->user_id, (int) $p->id, $year)) return false;   // cancelled for this student
        // Promoted into a later year: their new class's fees must not be billed to the year they left.
        if ($sr->session && $sr->session > $year) return false;
        if ($sr->admitted_session !== $year) return $category !== 'new';

        // Admitted this year: nothing for the terms before they joined. In the term they join the new-student fee
        // takes the place of their class's regular fee; from the next term they pay the regular fee.
        $term = (int) $p->term;
        $joined = (int) $sr->admitted_term ?: 1;
        if ($term && $term < $joined) return false;
        $joining = !$term || $term === $joined;
        if ($category === 'new') return $joining;
        if ($category === 'old') return !$joining;

        return !$joining || !$p->my_class_id || !Payment::where(['year' => $year, 'my_class_id' => $p->my_class_id, 'term' => $p->term, 'student_category' => 'new'])->exists();
    }

    /**
     * Whether a fee is due yet: a term's fees are billed only once that term has started (a later term's
     * amount may still change). Fees without a term are due for the whole year; past years are all due.
     */
    public static function isDue(Payment $p, string $year): bool
    {
        [$ty, $tt] = FinancePeriod::termOf(now());
        $now = $ty.'-'.($ty + 1);

        return $year < $now || ($year === $now && (!$p->term || (int) $p->term <= $tt));
    }

    /** The term running now in the given session (1 before it starts, 3 after it ends). */
    public static function termNow(?string $session = null): int
    {
        $session = $session ?: Qs::getCurrentSession();
        [$ty, $tt] = FinancePeriod::termOf(now());
        $now = $ty.'-'.($ty + 1);

        return $session === $now ? $tt : ($session > $now ? 1 : 3);
    }

    /** Term a service charge or shop sale belongs to. */
    /**
     * What a student still owes for a report card: fees up to the report's term (and earlier years), so a later
     * term already billed does not hold back this term's report. Without an exam: what is owed now.
     */
    public static function owedForReport(int $studentId, ?int $examId = null): float
    {
        $exam = $examId ? DB::table('exams')->find($examId) : null;
        if (!$exam || !$exam->term) { $all = Money::r(self::termInvoice($studentId)['total']); return $all < 1 ? 0.0 : $all; }
        $upTo = $exam->year.':'.(int) $exam->term;
        $owed = 0.0;
        foreach (PaymentRecord::where('student_id', $studentId)->with('payment')->get() as $pr) {
            if (!$pr->payment || $pr->year.':'.(int) $pr->payment->term > $upTo) continue;
            $owed += $pr->billAmount() - Money::r($pr->discount) - Money::r($pr->amt_paid);
        }
        foreach (OptionalFeeCharge::where('student_id', $studentId)->get() as $c) {
            if ($c->year.':'.self::chargeTerm($c) > $upTo) continue;
            $owed += Money::r($c->amount) - Money::r($c->amt_paid);
        }

        // Less than GHS 1 left (pennies from rounding) does not hold a report back.
        return Money::r($owed) < 1 ? 0.0 : Money::r($owed);
    }

    public static function chargeTerm(OptionalFeeCharge $c): int
    {
        return $c->group === 'sales' ? FinanceSummary::saleTerm($c->created_at ?: now(), $c->year) : ((int) $c->term ?: 1);
    }

    /** Create the student's school-fee records for the session, for the terms that have started (idempotent). */
    public static function billSchoolFees(StudentRecord $sr, string $year): void
    {
        if ($sr->not_billed) return;   // never billed (e.g. the owner's children)
        $created = [];
        // A term already behind the student and billed to them is closed: moving class does not bill the new class's fees for it.
        $now = self::termNow($year);
        $billedTerms = PaymentRecord::where(['student_id' => $sr->user_id, 'year' => $year])->with('payment')->get()
            ->map(function ($pr) { return (int) optional($pr->payment)->term; })->filter()->unique()->all();
        foreach (self::paymentsFor($sr, $year) as $p) {
            if (!self::isDue($p, $year)) continue;
            if ($p->term && (int) $p->term < $now && in_array((int) $p->term, $billedTerms, true)) continue;
            $rec = PaymentRecord::firstOrCreate(['student_id' => $sr->user_id, 'payment_id' => $p->id, 'year' => $year]);
            $rec->ref_no ?: $rec->update(['ref_no' => mt_rand(100000, 99999999)]);
            if ($rec->wasRecentlyCreated) $created[] = $rec->id;
        }
        self::applyDiscount($sr, $year);

        // A "next term only" discount (e.g. early payment) comes off the first new term's tuition, once.
        $standing = self::standingDiscount($sr->fee_discount_id);   // never on a staff child's bill
        if ($created && $sr->next_discount_id && !($standing && $standing->staff) && ($d = FeeDiscount::find($sr->next_discount_id))) {
            foreach (PaymentRecord::whereIn('id', $created)->with('payment.items')->get() as $pr) {
                $off = $pr->payment ? $d->offFor($pr->payment) : 0;
                if ($off <= 0) continue;
                $discount = Money::r(min($pr->discount + $off, $pr->billAmount()));
                $bal = Money::r($pr->billAmount() - $discount - $pr->amt_paid);
                $pr->update(['once_discount_id' => $d->id, 'once_discount' => Money::r($discount - $pr->discount),
                    'discount' => $discount, 'discount_fixed' => true, 'balance' => max($bal, 0), 'paid' => $bal <= 0 ? 1 : 0]);
                $sr->update(['next_discount_id' => null]);
                break;
            }
        }
    }

    /** One term of this year looked at on its own; null for a term with nothing on it (e.g. not started). */
    public static function invoiceOf(int $studentId, int $term): ?array
    {
        $invoice = self::termInvoice($studentId, $term);

        return count($invoice['table']) ? $invoice : null;
    }

    /** The one-time discount this term's school fees were given, if any. */
    public static function onceGiven(int $studentId, string $year): ?PaymentRecord
    {
        return EarlyPayment::bills($studentId, $year, self::termNow($year))->first(function ($pr) { return $pr->once_discount_id && Money::r($pr->once_discount) > 0; });
    }

    /**
     * Take a one-time discount (a "next term only" type, e.g. 5% early payment) off this term's school fees now.
     * Given once: choosing it again changes nothing. Returns [ok, message].
     */
    public static function giveOnce(StudentRecord $sr, FeeDiscount $d, string $year): array
    {
        return DB::transaction(function () use ($sr, $d, $year) {
            $term = self::termNow($year);
            $standing = self::standingDiscount($sr->fee_discount_id);
            if ($standing && $standing->staff) return [false, $d->name.' cannot be added to the staff children\'s discount.'];
            $bills = EarlyPayment::bills((int) $sr->user_id, $year, $term, true);
            if ($given = $bills->first(function ($pr) { return Money::r($pr->once_discount) > 0; })) {
                if ((int) $given->once_discount_id === (int) $d->id) return [true, null];
                return [false, 'Term '.$term.' already has a one-time discount. Clear it first.'];
            }
            if ($bills->contains(function ($pr) { return Money::r($pr->early_discount) > 0; })) return [false, 'Term '.$term.' already has the early payment discount.'];
            foreach ($bills->sortByDesc(function ($pr) { return self::tuitionBase($pr->payment); }) as $pr) {
                $off = $d->offFor($pr->payment);
                if ($off <= 0) continue;
                $owed = Money::r($pr->billAmount() - $pr->discount - $pr->amt_paid);
                if ($owed < $off) return [false, 'Not applied: only '.Money::fmt(max($owed, 0)).' is still owed on '.$pr->payment->title.'.'];
                $bal = Money::r($owed - $off);
                $pr->update(['once_discount_id' => $d->id, 'once_discount' => $off, 'discount' => Money::r($pr->discount + $off), 'discount_fixed' => true, 'balance' => $bal, 'paid' => $bal <= 0 ? 1 : 0]);
                // Saved earlier for next term and given now: it does not come off next term as well.
                if ((int) $sr->next_discount_id === (int) $d->id) $sr->update(['next_discount_id' => null]);

                return [true, Money::fmt($off).' taken off Term '.$term.' school fees.'];
            }

            return [false, 'Term '.$term.' has no tuition billed for this discount.'];
        });
    }

    /** Put a one-time discount back on this term's school fees. */
    public static function takeBackOnce(StudentRecord $sr, string $year): ?string
    {
        return DB::transaction(function () use ($sr, $year) {
            $term = self::termNow($year);
            $back = 0.0;
            foreach (EarlyPayment::bills((int) $sr->user_id, $year, $term, true) as $pr) {
                $off = Money::r($pr->once_discount);
                if ($off <= 0) continue;
                $discount = Money::r(max($pr->discount - $off, 0));
                $bal = Money::r($pr->billAmount() - $discount - $pr->amt_paid);
                $pr->update(['once_discount_id' => null, 'once_discount' => 0, 'discount' => $discount, 'balance' => max($bal, 0), 'paid' => $bal <= 0 ? 1 : 0]);
                $back += $off;
            }

            return $back > 0 ? Money::fmt($back).' put back on Term '.$term.' school fees.' : null;
        });
    }

    /**
     * Bill every current student for the terms that have started (run nightly, so a new term is billed on
     * its first day): school fees, and once per new term the services each student had last term, at the
     * prices in Fee setup now (prices can change before a term reopens). Returns the number of new bills.
     */
    public static function billDueTerms(): int
    {
        $year = Qs::getCurrentSession();
        $term = self::termNow($year);
        $before = PaymentRecord::where('year', $year)->count() + OptionalFeeCharge::where('year', $year)->count();
        $students = StudentRecord::where('grad', 0)->get();
        $students->each(function (StudentRecord $sr) use ($year) {
            self::billSchoolFees($sr, $year);
        });

        // Services carry into a new term once (a student taken off a service this term stays off).
        $key = $year.':'.$term;
        $done = DB::table('settings')->where('type', 'services_billed_term')->value('description');
        if ($done !== $key) {
            [$py, $pt] = $term > 1 ? [$year, $term - 1] : [((int) substr($year, 0, 4) - 1).'-'.substr($year, 0, 4), 3];
            foreach ($students as $sr) {
                if ($sr->status === 'away') continue;
                if (OptionalFeeCharge::where(['student_id' => $sr->user_id, 'year' => $year, 'term' => $term])->whereNotIn('group', ['sales', 'direct'])->exists()) continue;
                $plan = self::plannedServices($sr, $key);
                if ($plan !== null) {
                    self::syncOptional($sr->user_id, $year, $plan);
                    continue;
                }
                if (!$done || School::has('services_no_carry_over')) continue;
                $last = OptionalFeeCharge::where(['student_id' => $sr->user_id, 'year' => $py, 'term' => $pt])->whereNotIn('group', ['sales', 'direct'])->get();
                if ($last->isNotEmpty()) self::syncOptional($sr->user_id, $year, self::selectionOf($last));
            }
            DB::table('settings')->updateOrInsert(['type' => 'services_billed_term'], ['description' => $key]);
        }

        return PaymentRecord::where('year', $year)->count() + OptionalFeeCharge::where('year', $year)->count() - $before;
    }

    /* ------------------------------------------------------------------
     | Tuition discounts
     * -----------------------------------------------------------------*/

    /**
     * The part of a fee a tuition discount applies to: its "Tuition" items, or the whole fee if it is not itemised.
     * Bills set per student (books, admission, imported items) carry no tuition.
     */
    public static function tuitionBase(Payment $p): float
    {
        if ($p->student_category === 'opening') return 0.0;
        $p->loadMissing('items');
        if ($p->items->isEmpty()) {
            return Money::r($p->amount);
        }

        return Money::r($p->items->filter(function ($i) { return stripos($i->name, 'tuition') !== false; })->sum('amount'));
    }

    /** A student's standing discount type (their record in school, not an old graduated one). */
    public static function discountOf(int $studentId): ?FeeDiscount
    {
        return self::standingDiscount(StudentRecord::where('user_id', $studentId)->orderBy('grad')->orderByDesc('id')->value('fee_discount_id'));
    }

    /**
     * How a bill's discount falls on its items: at the type's rates when that is the discount it carries, otherwise
     * tuition first and P.T.A last; then what early payment took off, tuition first. Returns [items, discount, off per item].
     */
    protected static function itemOffs(PaymentRecord $pr, ?FeeDiscount $d): array
    {
        [$items, $discount] = FinanceSummary::billItems($pr);
        $early = min(Money::r($pr->early_discount), $discount);
        $base = Money::r($discount - $early);
        $whole = $pr->payment->items->isEmpty();
        $offs = $d && $d->kind !== 'fixed' ? array_map(function ($i) use ($d, $whole) { return $d->offOn($whole ? 'tuition' : FeeDiscount::itemKey($i[0]), Money::r($i[1])); }, $items) : [];
        if (!$offs || abs(array_sum($offs) - $base) >= 0.01) $offs = FinanceSummary::spread($items, $base);
        if ($early > 0) {
            $left = array_map(function ($i, $o) { return [$i[0], Money::r($i[1] - $o)]; }, $items, $offs);
            foreach (FinanceSummary::spread($left, $early) as $k => $o) $offs[$k] = Money::r($offs[$k] + $o);
        }

        return [$items, $discount, $offs];
    }

    /** What a student is still charged for tuition on a bill, after their discount. */
    public static function tuitionLeft(PaymentRecord $pr, ?FeeDiscount $d): float
    {
        if (!$pr->payment || $pr->payment->student_category === 'opening') return 0.0;
        [$items, , $offs] = self::itemOffs($pr, $d);
        $whole = $pr->payment->items->isEmpty();
        $sum = 0;
        foreach ($items as $k => [$name, $amount]) if ($whole || FeeDiscount::itemKey($name) === 'tuition') $sum += $amount - $offs[$k];

        return Money::r($sum);
    }

    /** Recalculate the discount on a student's school-fee records for a session. */
    public static function applyDiscount(StudentRecord $sr, ?string $year = null): void
    {
        $year = $year ?: Qs::getCurrentSession();
        $d = self::standingDiscount($sr->fee_discount_id);

        PaymentRecord::where(['student_id' => $sr->user_id, 'year' => $year])->with('payment.items')->get()
            ->each(function (PaymentRecord $pr) use ($d) {
                self::writeDiscount($pr, $d);
            });
    }

    /**
     * The student's discount type was changed (Assign services). Bills with a set discount (imported bills, or
     * an early-payment discount) move by the difference between the old and new types; the rest follow the new type.
     */
    public static function changeDiscount(StudentRecord $sr, $previousId, ?string $year = null): void
    {
        $year = $year ?: Qs::getCurrentSession();
        $old = self::standingDiscount($previousId);
        $new = self::standingDiscount($sr->fee_discount_id);
        $term = self::termNow($year);

        PaymentRecord::where(['student_id' => $sr->user_id, 'year' => $year])->with('payment.items')->get()
            ->each(function (PaymentRecord $pr) use ($old, $new, $term) {
                self::freeForStaff($pr, $new, $term);
                if (!$pr->discount_fixed || !$pr->payment) {
                    self::writeDiscount($pr, $new);
                    return;
                }
                $was = $old ? $old->offFor($pr->payment) : 0.0;
                $now = $new ? $new->offFor($pr->payment) : 0.0;
                if (Money::r($was) === Money::r($now)) return;
                // What early payment took off is kept apart.
                $early = Money::r($pr->early_discount);
                $has = Money::r($pr->discount - $early);
                // An imported bill may already carry this discount with no type set: it is not taken off again.
                if (!$old && $has >= Money::r($now)) return;
                // The old type was set for next term only, so it is not in this bill: there is nothing to put back.
                if ($has < Money::r($was)) $was = 0.0;
                $most = min(max($now, self::tuitionBase($pr->payment), $has), $pr->billAmount());
                $discount = Money::r(min(min(max($has - $was + $now, 0), $most) + $early, $pr->billAmount()));
                $bal = Money::r($pr->billAmount() - $discount - Money::r($pr->amt_paid));
                $pr->update(['discount' => $discount, 'balance' => max($bal, 0), 'paid' => $bal <= 0 ? 1 : 0]);
            });
    }

    /**
     * The student's discount type was changed for next term: the bills up to this term keep the discount they
     * have (also when fees are recalculated at night), and only later terms follow the new type.
     */
    public static function changeDiscountNextTerm(StudentRecord $sr, ?string $year = null): void
    {
        $year = $year ?: Qs::getCurrentSession();
        $now = self::termNow($year);
        $d = self::standingDiscount($sr->fee_discount_id);

        PaymentRecord::where(['student_id' => $sr->user_id, 'year' => $year])->with('payment.items')->get()
            ->each(function (PaymentRecord $pr) use ($d, $now) {
                self::freeForStaff($pr, $d, $now);
                if ($pr->payment && (int) $pr->payment->term > $now) self::writeDiscount($pr, $d);
                elseif (!$pr->discount_fixed) $pr->update(['discount_fixed' => true]);
            });
    }

    /**
     * Choosing the staff children's discount also covers a later term already billed with a discount entered by
     * hand: that bill follows the type from then on. A bill for an amount of its own stays as it was set.
     */
    protected static function freeForStaff(PaymentRecord $pr, ?FeeDiscount $d, int $term): void
    {
        if (!$d || !$d->staff || !$pr->discount_fixed || !$pr->payment || $pr->payment->student_category === 'opening') return;
        if ((int) $pr->payment->term <= $term || Money::r($pr->billAmount()) !== Money::r($pr->payment->amount)) return;
        $pr->update(['discount_fixed' => false]);
    }

    /** After a fee's amount/breakdown changes, refresh every student's discount on it. */
    public static function refreshPaymentDiscounts(Payment $payment): void
    {
        $payment->load('items');
        $ids = StudentRecord::whereIn('user_id', PaymentRecord::where('payment_id', $payment->id)->pluck('student_id'))
            ->pluck('fee_discount_id', 'user_id');

        PaymentRecord::where('payment_id', $payment->id)->get()->each(function (PaymentRecord $pr) use ($payment, $ids) {
            $pr->setRelation('payment', $payment);
            self::writeDiscount($pr, self::standingDiscount($ids[$pr->student_id] ?? null));
        });
    }

    /** A student's standing discount type ("next term only" types are not standing). */
    public static function standingDiscount($id): ?FeeDiscount
    {
        $d = $id ? FeeDiscount::find($id) : null;

        return $d && !$d->next_term_only ? $d : null;
    }

    protected static function writeDiscount(PaymentRecord $pr, ?FeeDiscount $d): void
    {
        if (!$pr->payment) {
            return;
        }
        // A discount set on this student's bill stays as it is; otherwise it follows their discount type.
        // What early payment took off is added to it.
        $discount = $pr->discount_fixed ? Money::r($pr->discount) : Money::r(min(($d ? $d->offFor($pr->payment) : 0.0) + Money::r($pr->early_discount), max($pr->billAmount(), 0)));
        $owed = max($pr->billAmount() - $discount, 0);
        $paid = Money::r($pr->amt_paid);
        $pr->update(['discount' => $discount, 'balance' => max($owed - $paid, 0), 'paid' => $paid >= $owed ? 1 : 0]);
    }

    /**
     * "Staff child" and the staff children's discount go together: ticking one brings the other, unticking it
     * takes the discount off. Returns [discount type id, staff child].
     */
    public static function staffChoice(bool $ticked, $standing, bool $wasTicked = false): array
    {
        $isStaff = $standing && FeeDiscount::where('id', $standing)->value('staff');
        if ($ticked && !$isStaff) {
            $staff = FeeDiscount::where(['staff' => true, 'active' => true])->orderBy('id')->value('id');

            return [$staff ?: $standing, true];
        }
        if (!$ticked && $isStaff) return $wasTicked ? [null, false] : [$standing, true];

        return [$standing, $ticked];
    }

    public static function discountOptions(): array
    {
        return FeeDiscount::where('active', true)->orderBy('next_term_only')->orderBy('name')->get()
            ->map(function ($d) { return ['id' => $d->id, 'name' => $d->name, 'label' => $d->label(), 'kind' => $d->kind ?: 'percent', 'percent' => (float) $d->percent, 'amount' => (float) $d->amount, 'next_term_only' => $d->next_term_only, 'staff' => $d->staff, 'rates' => (object) $d->rateList()]; })->values()->all();
    }

    /** Payment amount follows its breakdown when one exists. */
    public static function syncItems(Payment $payment, array $items): void
    {
        $payment->items()->delete();
        $clean = collect($items)->filter(function ($i) {
            return trim((string) ($i['name'] ?? '')) !== '' && is_numeric($i['amount'] ?? null);
        })->values();

        foreach ($clean as $n => $i) {
            $payment->items()->create(['name' => trim($i['name']), 'amount' => Money::r($i['amount']), 'sort' => $n]);
        }

        if ($clean->count()) {
            $payment->update(['amount' => Money::r($clean->sum('amount'))]);
        }
        self::refreshPaymentDiscounts($payment);
    }

    /* ------------------------------------------------------------------
     | Additional services
     * -----------------------------------------------------------------*/

    /**
     * Normalise the services picked on the admission/edit form.
     * Input: feeding[] / extracurricular[] / books[] (fee option ids), bus_route_id, bus_direction.
     * Returns the charge rows (group, label, amount, keys) they produce.
     */
    public static function chargesFromSelection(array $sel, ?int $studentId = null): array
    {
        $d = $studentId ? self::discountOf($studentId) : null;
        // The student's discount, when their type covers the service: amount is after it.
        $priced = function (string $key, array $row) use ($d) {
            $off = $d ? $d->offService($key, $row['label'], Money::r($row['amount'])) : 0.0;

            return ['amount' => Money::r($row['amount'] - $off), 'discount' => $off] + $row;
        };
        $classType = $studentId ? (int) DB::table('student_records as sr')->join('my_classes as c', 'c.id', '=', 'sr.my_class_id')->where('sr.user_id', $studentId)->value('c.class_type_id') : null;
        $ids = collect(['feeding', 'extracurricular'])
            ->flatMap(function ($g) use ($sel) { return (array) ($sel[$g] ?? []); })
            ->filter()->map(function ($v) { return (int) $v; })->unique();

        $rows = FeeOption::whereIn('id', $ids)->where('active', true)->orderBy('sort')->orderBy('id')->get()
            ->map(function (FeeOption $o) use ($classType, $priced) {
                return $priced($o->group === 'feeding' ? 'feeding' : 'clubs', ['group' => $o->group, 'label' => $o->name, 'amount' => $o->priceFor($classType), 'fee_option_id' => $o->id, 'bus_route_id' => null, 'bus_direction' => null]);
            })->all();

        $routeId = (int) ($sel['bus_route_id'] ?? 0);
        $dir = $sel['bus_direction'] ?? null;
        if ($routeId && isset(BusRoute::DIRECTIONS[$dir]) && ($route = BusRoute::where('active', true)->find($routeId))) {
            $rows[] = $priced('bus', [
                'group' => 'bus',
                'label' => 'Bus · '.$route->name.' ('.BusRoute::DIRECTIONS[$dir].')',
                'amount' => $route->priceFor($dir),
                'fee_option_id' => null,
                'bus_route_id' => $route->id,
                'bus_direction' => $dir,
            ]);
        }

        return $rows;
    }

    /**
     * Share of the term's service price still to pay when a service starts today (schools with
     * service_prices_by_level and the school days of the term set): school days left ÷ school days in
     * the term, counting Monday–Friday up to Term ends. 1 when not set up or before the term starts.
     */
    public static function termShareLeft(): float
    {
        if (!School::has('service_prices_by_level')) return 1.0;
        // From the school calendar when this term's dates are entered (mid-term break left out).
        if (($share = SchoolCalendar::shareLeft()) !== null) return $share;
        $days = (int) Qs::getSetting('term_days');
        $ends = Qs::getSetting('term_ends');
        $begins = Qs::getSetting('term_begins');
        if (!School::has('service_prices_by_level') || $days < 1 || !$ends) return 1.0;
        try { $end = \Carbon\Carbon::parse($ends)->startOfDay(); $start = $begins ? \Carbon\Carbon::parse($begins)->startOfDay() : null; } catch (\Throwable $e) { return 1.0; }
        // "Term begins" is often already set to next term's first day: then it says nothing about this term.
        if ($start && $start->gt($end)) $start = null;
        $from = today()->max($start ?: today());
        // Never a free service: after the term's last day the whole term is charged.
        if ($from->gt($end)) return 1.0;
        $left = 0;
        for ($d = $from->copy(); $d->lte($end); $d->addDay()) if ($d->isWeekday()) $left++;

        return min(1.0, $left / $days);
    }

    /**
     * Make the student's feeding, bus and extra-curricular charges for this term
     * match the selection (services are billed term by term at that term's price).
     * Unpaid charges that were deselected are removed; charges with payments are
     * kept (they must be reset first) and reported. Earlier terms are not touched.
     * Shop sales are never touched here: they are sold and returned under Sales.
     */
    public static function syncOptional(int $studentId, string $year, array $sel, bool $byDays = false, ?int $term = null): array
    {
        $term = $term ?: self::termNow($year);
        $wanted = collect(self::chargesFromSelection($sel, $studentId));
        // Started mid-term (admission or a new service): only the school days left are charged.
        $share = $byDays ? self::termShareLeft() : 1.0;
        $existing = OptionalFeeCharge::where(['student_id' => $studentId, 'year' => $year, 'term' => $term])->whereNotIn('group', ['sales', 'direct'])->get();
        $key = function ($r) { return ($r['fee_option_id'] ?? '').'|'.($r['bus_route_id'] ?? '').'|'.($r['bus_direction'] ?? ''); };

        $kept = [];
        foreach ($existing as $c) {
            // Imported without a service link: its amount and payments stay. A bus route chosen now is attached to it.
            if (!$c->fee_option_id && !$c->bus_route_id) {
                $bus = $c->group === 'bus' ? $wanted->firstWhere('group', 'bus') : null;
                if ($bus) $c->update(['bus_route_id' => $bus['bus_route_id'], 'bus_direction' => $bus['bus_direction'], 'label' => $bus['label']]);
                continue;
            }
            $k = $key($c->toArray());
            if ($wanted->contains(function ($w) use ($key, $k) { return $key($w) === $k; })) {
                if ($c->stopped) $c->update(['stopped' => false]);   // chosen again
                // Still at this price before discount: it follows the student's discount now.
                $w = $wanted->first(function ($w) use ($key, $k) { return $key($w) === $k; });
                if (Money::r($c->discount) !== Money::r($w['discount']) && Money::r($c->amount + $c->discount) === Money::r($w['amount'] + $w['discount']) && Money::r($c->amt_paid) <= Money::r($w['amount'])) {
                    $c->update(['amount' => $w['amount'], 'discount' => $w['discount']]);
                }
                continue;
            }
            // A billed service stays billed: it is marked stopped (not carried into next term).
            // Only the super admin can take an unpaid charge off completely.
            if (Money::r($c->amt_paid) <= 0 && Qs::userIsSuperAdmin()) {
                $c->delete();
                continue;
            }
            if (!$c->stopped) $c->update(['stopped' => true]);
            $kept[] = $c->label;
        }

        $have = $existing->map(function ($c) use ($key) { return $key($c->toArray()); });
        foreach ($wanted as $w) {
            if (!$have->contains($key($w))) {
                if ($share < 1) { $w['amount'] = Money::r($w['amount'] * $share); $w['discount'] = Money::r($w['discount'] * $share); }
                if (DB::table('student_records')->where('user_id', $studentId)->value('not_billed')) $w['amount'] = $w['discount'] = 0.0;
                OptionalFeeCharge::create($w + ['student_id' => $studentId, 'year' => $year, 'term' => $term, 'amt_paid' => 0]);
            }
        }

        // Shop items picked on the admission form are sold straight away.
        foreach ((array) ($sel['sales'] ?? []) as $itemId) {
            if ($item = InventoryItem::where('active', true)->find((int) $itemId)) {
                self::sell($studentId, $year, $item, 1);
            }
        }

        return $kept;
    }

    /**
     * Sell an item to a student: adds it to their additional fees and takes it out of stock.
     * A hand-down from a sibling is recorded at no charge and does not touch stock.
     */
    public static function sell(int $studentId, string $year, InventoryItem $item, int $qty, ?int $handedDownFrom = null, ?string $date = null): OptionalFeeCharge
    {
        $handDown = $handedDownFrom !== null;
        $label = $item->name.($qty > 1 ? ' × '.$qty : '');
        if ($handDown) {
            $from = \App\User::find($handedDownFrom);
            $label .= ' (handed down from '.optional($from)->name.')';
        }
        $price = $handDown ? 0.0 : Money::r($item->price * $qty);
        $d = self::discountOf($studentId);
        $off = $d ? $d->offService(FeeDiscount::shopKey($item->category), $label, $price) : 0.0;
        $charge = OptionalFeeCharge::create([
            'student_id' => $studentId, 'year' => $year, 'group' => 'sales', 'label' => $label,
            'inventory_item_id' => $item->id, 'qty' => $qty, 'handed_down_from' => $handedDownFrom,
            'amount' => Money::r($price - $off), 'discount' => $off, 'amt_paid' => 0,
        ]);
        if (!$handDown) {
            $item->decrement('stock', $qty);
            StockMovement::create(['item_id' => $item->id, 'qty' => -$qty, 'type' => 'sale', 'charge_id' => $charge->id,
                'note' => 'Sold to '.optional(\App\User::find($studentId))->name, 'user_id' => auth()->id(), 'date' => $date ?: now()->toDateString()]);
        }

        return $charge;
    }

    /** The current selection (this term's services, or the latest term's before it is billed), in the shape the form uses. */
    /** The term after ($year, $term): [year, term]. */
    public static function nextTerm(string $year, int $term): array
    {
        $start = (int) substr($year, 0, 4);

        return $term < 3 ? [$year, $term + 1] : [($start + 1).'-'.($start + 2), 1];
    }

    /** Services set on the student's edit page for the term "$key" (year:term), or null. */
    public static function plannedServices(StudentRecord $sr, string $key): ?array
    {
        $plan = json_decode((string) $sr->next_services, true);

        return ($plan['for'] ?? null) === $key ? (array) ($plan['services'] ?? []) : null;
    }

    /** What the student takes next term: as set on the edit page, otherwise what they take now. */
    public static function nextServices(StudentRecord $sr, string $year): array
    {
        [$nYear, $nTerm] = self::nextTerm($year, self::termNow($year));

        return self::plannedServices($sr, $nYear.':'.$nTerm) ?? self::carriedServices($sr->user_id, $year);
    }

    /** This term's services, carried into next term; none when the school bills next term only for what staff add. */
    public static function carriedServices(int $studentId, string $year): array
    {
        return School::has('services_no_carry_over')
            ? ['feeding' => [], 'extracurricular' => [], 'sales' => [], 'bus_route_id' => '', 'bus_direction' => '']
            : self::selectionFor($studentId, $year);
    }

    /** Set the student's services from next term. This term's services and bills do not change. */
    public static function planServices(StudentRecord $sr, string $year, array $sel): void
    {
        unset($sel['sales']);
        [$nYear, $nTerm] = self::nextTerm($year, self::termNow($year));
        $sr->update(['next_services' => json_encode(['for' => $nYear.':'.$nTerm, 'services' => $sel])]);
    }

    public static function selectionFor(int $studentId, string $year): array
    {
        $all = OptionalFeeCharge::where('student_id', $studentId)->whereNotIn('group', ['sales', 'direct'])
            ->where(function ($q) use ($year) {
                $q->where('year', '<', $year)->orWhere(function ($q) use ($year) { $q->where('year', $year)->where('term', '<=', self::termNow($year)); });
            })->get();
        $latest = $all->map(function ($c) { return $c->year.':'.(int) $c->term; })->max();

        return self::selectionOf($all->filter(function ($c) use ($latest) { return $c->year.':'.(int) $c->term === $latest; }));
    }

    /** A set of service charges as a form selection. */
    public static function selectionOf(Collection $charges): array
    {
        $charges = $charges->reject(function ($c) { return !empty($c->stopped); });
        $bus = $charges->firstWhere('group', 'bus');
        $ids = function ($g) use ($charges) {
            return $charges->where('group', $g)->pluck('fee_option_id')->filter()->map(function ($v) { return (int) $v; })->values()->all();
        };

        return [
            'feeding' => $ids('feeding'),
            'extracurricular' => $ids('extracurricular'),
            'sales' => [],
            'bus_route_id' => $bus ? (int) $bus->bus_route_id : '',
            'bus_direction' => $bus ? $bus->bus_direction : '',
        ];
    }

    /** Active options, shop items and routes for the forms. */
    public static function catalogue(): array
    {
        $options = FeeOption::where('active', true)->orderBy('sort')->orderBy('id')->get();
        $groups = collect(FeeOption::GROUPS)->map(function ($label, $g) use ($options) {
            return [
                'key' => $g,
                'label' => $label,
                'options' => $options->where('group', $g)->map(function ($o) {
                    return ['id' => $o->id, 'name' => $o->name, 'amount' => Money::r($o->amount), 'levels' => array_map('intval', (array) $o->class_type_ids)];
                })->values(),
            ];
        })->values();
        $groups->push([
            'key' => 'sales',
            'label' => 'Shop items',
            'options' => InventoryItem::where('active', true)->where('stock', '>', 0)->orderBy('category')->orderBy('name')->get()->map(function ($i) {
                return ['id' => $i->id, 'name' => $i->name, 'amount' => Money::r($i->price), 'stock' => (int) $i->stock, 'discount_key' => FeeDiscount::shopKey($i->category)];
            })->values(),
        ]);

        return [
            'groups' => $groups->values(),
            'routes' => BusRoute::where('active', true)->orderBy('name')->get()->map(function ($r) {
                return ['id' => $r->id, 'name' => $r->name, 'both' => Money::r($r->amount_both), 'one_way' => Money::r($r->amount_one_way)];
            })->values(),
            'directions' => collect(BusRoute::DIRECTIONS)->map(function ($label, $k) { return ['value' => $k, 'label' => $label]; })->values(),
            // Each class's level, so the form shows only the services offered to it.
            'classLevels' => DB::table('my_classes')->pluck('class_type_id', 'id'),
        ];
    }

    /* ------------------------------------------------------------------
     | Statement: both invoices with breakdowns and running balances
     * -----------------------------------------------------------------*/

    /** A bill's items for the statement: they add up to the bill (before its discount). */
    protected static function statementItems(PaymentRecord $pr): array
    {
        [$items, $discount] = FinanceSummary::billItems($pr);
        $less = Money::r($discount - Money::r($pr->discount));
        if ($less > 0) $items[] = ['Adjustment', -$less];

        return array_map(function ($i) { return ['name' => $i[0], 'amount' => Money::r($i[1])]; }, $items);
    }

    public static function statement(int $studentId, ?string $year = null, bool $withUrls = false): array
    {
        $records = PaymentRecord::where('student_id', $studentId)->with(['payment.items', 'receipt'])
            ->when($year, function ($q) use ($year) { $q->where('year', $year); })
            ->orderByDesc('year')->orderBy('id')->get()
            ->filter(function ($pr) { return $pr->payment; });

        // The bill whose payment would complete a term's school fees early, and how much that takes.
        $early = [];
        $set = EarlyPayment::setting();
        if ($set && (!$year || $year === $set['year'])) {
            $bills = EarlyPayment::bills($studentId, $set['year'], (int) $set['term']);
            $open = $bills->filter(function ($pr) { return Money::r($pr->billAmount() - $pr->discount - $pr->amt_paid) > 0; });
            if ($open->count() === 1 && ($offer = EarlyPayment::offer($bills, self::discountOf($studentId), $set['year'], (int) $set['term']))) {
                $early[$open->first()->id] = ['amount' => $offer['school'], 'by' => $offer['by'], 'date' => $offer['date']];
            }
        }

        $school = $records->map(function ($pr) use ($withUrls, $early) {
            $gross = $pr->billAmount();
            $discount = Money::r($pr->discount);
            $amount = max($gross - $discount, 0);
            $paid = Money::r($pr->amt_paid);

            return [
                'id' => Qs::hash($pr->id),
                'title' => $pr->payment->title,
                'gross' => $gross,
                'discount' => $discount,
                'category' => $pr->payment->student_category ?: 'all',
                'ref_no' => $pr->ref_no,
                'year' => $pr->year,
                // A fee without a term counts as Term 1 (as on the class list).
                'term' => (int) ($pr->payment->term ?: 1),
                'amount' => $amount,
                'paid' => $paid,
                'balance' => max($amount - $paid, 0),
                'early' => $early[$pr->id] ?? null,
                'cleared' => (bool) $pr->paid,
                // The items of this student's own bill, adding up to it (see FinanceSummary::billItems).
                'items' => $pr->payment->items->count() ? self::statementItems($pr) : [],
                'receipts' => $pr->receipt->sortByDesc('id')->map(function ($r) use ($withUrls) {
                    return ['id' => 's'.$r->id, 'number' => 'SF-'.str_pad($r->id, 6, '0', STR_PAD_LEFT), 'amount' => Money::r($r->amt_paid), 'balance' => Money::r($r->balance), 'date' => optional($r->paid_on)->toDateString(),
                        'urls' => $withUrls ? \App\Http\Controllers\SupportTeam\ReceiptController::urls('school', $r->id) : null];
                })->values(),
                'urls' => $withUrls ? [
                    'pay' => route('payments.pay_now', Qs::hash($pr->id)),
                    'reset' => Qs::userIsSuperAdmin() ? route('payments.reset_record', Qs::hash($pr->id)) : null,
                    'cancel' => BillCancel::urlFor('school', $pr->id),
                    'writeOff' => BillCancel::writeOffUrl('school', $pr->id),
                    'receipt' => route('payments.receipts', Qs::hash($pr->id)),
                ] : null,
            ];
        })->values();

        $charges = OptionalFeeCharge::where('student_id', $studentId)->with('receipts')
            ->when($year, function ($q) use ($year) { $q->where('year', $year); })
            ->orderByDesc('year')->orderByRaw("field(`group`, 'feeding', 'bus', 'extracurricular', 'sales')")->orderBy('id')->get();

        $optional = $charges->map(function (OptionalFeeCharge $c) use ($withUrls) {
            return [
                'id' => Qs::hash($c->id),
                'group' => $c->group,
                'group_label' => OptionalFeeCharge::GROUPS[$c->group] ?? ucfirst($c->group),
                'label' => $c->label.($c->group !== 'sales' && $c->term ? ' · Term '.$c->term : ''),
                'term' => self::chargeTerm($c),
                'year' => $c->year,
                'amount' => Money::r($c->amount),
                'paid' => Money::r($c->amt_paid),
                'balance' => $c->balance,
                'cleared' => $c->balance <= 0,
                'receipts' => $c->receipts->sortByDesc('id')->map(function ($r) use ($withUrls) {
                    return ['id' => 'o'.$r->id, 'number' => 'OF-'.str_pad($r->id, 6, '0', STR_PAD_LEFT), 'amount' => Money::r($r->amt_paid), 'balance' => Money::r($r->balance), 'date' => optional($r->paid_on)->toDateString(),
                        'urls' => $withUrls ? \App\Http\Controllers\SupportTeam\ReceiptController::urls('optional', $r->id) : null];
                })->values(),
                'urls' => $withUrls ? [
                    'pay' => route('optional_fees.pay', Qs::hash($c->id)),
                    'reset' => Qs::userIsSuperAdmin() ? route('optional_fees.reset', Qs::hash($c->id)) : null,
                    'cancel' => BillCancel::urlFor('optional', $c->id),
                    'writeOff' => BillCancel::writeOffUrl('optional', $c->id),
                ] : null,
            ];
        })->values();

        $sum = function (Collection $rows) {
            return ['amount' => Money::r($rows->sum('amount')), 'paid' => Money::r($rows->sum('paid')), 'balance' => Money::r($rows->sum('balance'))];
        };
        $t1 = $sum($school);
        $t2 = $sum($optional);

        return [
            'school' => ['records' => $school, 'totals' => $t1],
            'optional' => ['charges' => $optional, 'totals' => $t2],
            'totals' => [
                'amount' => $t1['amount'] + $t2['amount'],
                'paid' => $t1['paid'] + $t2['paid'],
                'balance' => $t1['balance'] + $t2['balance'],
            ],
        ];
    }

    /**
     * Account statement for one or more students over a period, like a bank statement:
     * opening balance, each bill (debit) and payment (credit) in date order with the running balance, closing balance.
     * Bills are school fees (less any discount) and additional fees / shop sales; payments are the receipts.
     */
    public static function accountStatement(array $studentIds, \Carbon\Carbon $from, \Carbon\Carbon $to): array
    {
        $names = DB::table('users')->whereIn('id', $studentIds)->pluck('name', 'id');
        $lines = collect();
        foreach (PaymentRecord::whereIn('student_id', $studentIds)->with('payment')->get() as $pr) {
            if (!$pr->payment) continue;
            $lines->push(['at' => $pr->created_at, 'student' => $names[$pr->student_id] ?? '', 'ref' => $pr->ref_no,
                'text' => $pr->payment->title.' · '.str_replace('-', '–', $pr->year).($pr->payment->term ? ' · Term '.$pr->payment->term : ''),
                'debit' => max($pr->billAmount(), 0.0), 'credit' => max(-$pr->billAmount(), 0.0)]);
            if ($pr->discount > 0) {
                $lines->push(['at' => $pr->created_at, 'student' => $names[$pr->student_id] ?? '', 'ref' => $pr->ref_no,
                    'text' => 'Discount · '.$pr->payment->title, 'debit' => 0.0, 'credit' => Money::r($pr->discount)]);
            }
        }
        foreach (OptionalFeeCharge::whereIn('student_id', $studentIds)->where('amount', '>', 0)->get() as $c) {
            $lines->push(['at' => $c->created_at, 'student' => $names[$c->student_id] ?? '', 'ref' => null,
                'text' => $c->label.($c->group !== 'sales' && $c->term ? ' · Term '.$c->term : ''), 'debit' => Money::r($c->amount), 'credit' => 0.0]);
        }
        $receipts = DB::table('receipts as r')->join('payment_records as pr', 'pr.id', '=', 'r.pr_id')->whereIn('pr.student_id', $studentIds)
            ->get(['r.id', 'r.paid_on', 'r.amt_paid', 'r.method', 'pr.student_id']);
        foreach ($receipts as $r) {
            $lines->push(['at' => \Carbon\Carbon::parse($r->paid_on), 'student' => $names[$r->student_id] ?? '', 'ref' => 'SF-'.str_pad($r->id, 6, '0', STR_PAD_LEFT),
                'text' => 'Payment'.($r->method ? ' · '.$r->method : ''), 'debit' => 0.0, 'credit' => Money::r($r->amt_paid)]);
        }
        $receipts = DB::table('optional_fee_receipts as r')->join('optional_fee_charges as c', 'c.id', '=', 'r.charge_id')->whereIn('c.student_id', $studentIds)
            ->get(['r.id', 'r.paid_on', 'r.amt_paid', 'r.method', 'c.student_id']);
        foreach ($receipts as $r) {
            $lines->push(['at' => \Carbon\Carbon::parse($r->paid_on), 'student' => $names[$r->student_id] ?? '', 'ref' => 'OF-'.str_pad($r->id, 6, '0', STR_PAD_LEFT),
                'text' => 'Payment'.($r->method ? ' · '.$r->method : ''), 'debit' => 0.0, 'credit' => Money::r($r->amt_paid)]);
        }

        // Bills before payments on the same moment, so the balance never dips below what was owed.
        $lines = $lines->filter(function ($l) { return $l['at']; })
            ->sortBy(function ($l) { return $l['at']->format('Y-m-d H:i:s').($l['debit'] > 0 ? '0' : '1'); })->values();
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();
        $opening = Money::r($lines->filter(function ($l) use ($start) { return $l['at']->lt($start); })->sum(function ($l) { return $l['debit'] - $l['credit']; }));
        $balance = $opening;
        $rows = $lines->filter(function ($l) use ($start, $end) { return $l['at']->between($start, $end); })->map(function ($l) use (&$balance) {
            $balance = Money::r($balance + $l['debit'] - $l['credit']);
            return ['date' => $l['at']->toDateString(), 'student' => $l['student'], 'ref' => $l['ref'], 'text' => $l['text'],
                'debit' => $l['debit'], 'credit' => $l['credit'], 'balance' => $balance];
        })->values();

        return ['opening' => $opening, 'rows' => $rows, 'billed' => Money::r($rows->sum('debit')), 'paid' => Money::r($rows->sum('credit')), 'closing' => $balance];
    }

    /**
     * The invoice for the current term: this term's school fees and this year's optional
     * services, plus a "balance brought forward" of everything still unpaid from earlier
     * terms and years, and the total now due.
     */
    public static function termInvoice(int $studentId, ?int $forTerm = null): array
    {
        $session = Qs::getCurrentSession();
        $records = PaymentRecord::where('student_id', $studentId)->with('payment')->get()->filter(function ($pr) { return $pr->payment; });
        $thisYear = $records->where('year', $session);
        // The current term is today's term when the current year is running (Aug–Dec, Jan–Apr, May–Jul);
        // otherwise the latest term billed this year. Fees without a term count as current.
        [$ty, $tt] = FinancePeriod::termOf(now());
        $term = $session === $ty.'-'.($ty + 1) ? $tt : $thisYear->map(function ($pr) { return (int) $pr->payment->term; })->filter()->max();
        // An earlier (or later) term of this year, looked at on its own: its bills, and what was unpaid before it.
        $nowTerm = $term;
        if ($forTerm) $term = $forTerm;
        $isCurrent = function ($pr) use ($session, $term) {
            return $pr->year === $session && (!$term || !$pr->payment->term || (int) $pr->payment->term === $term);
        };
        // Bills for later terms (already set up, not yet due) are left off this invoice.
        $isLater = function ($pr) use ($session, $term) {
            return $pr->year > $session || ($pr->year === $session && $term && (int) $pr->payment->term > $term);
        };
        $records = $records->reject($isLater);
        $line = function ($label, $amount, $paid) {
            // A negative amount is a credit (e.g. brought forward): it lowers what is due.
            if (Money::r($amount) < 0) return ['label' => 'Credit', 'amount' => 0.0, 'paid' => 0.0, 'balance' => Money::r($amount), 'credit' => Money::r(-$amount)];
            $amount = max(Money::r($amount), 0);
            return ['label' => $label, 'amount' => $amount, 'paid' => Money::r($paid), 'balance' => max($amount - Money::r($paid), 0)];
        };
        $termName = function ($pr) { return ($pr->payment->term ? 'Term '.$pr->payment->term.' · ' : '').str_replace('-', ' – ', $pr->year); };

        $current = $records->filter($isCurrent)->map(function ($pr) use ($line) {
            return $line($pr->payment->title, $pr->billAmount() - Money::r($pr->discount), $pr->amt_paid);
        })->values();
        // Services of this term and shop sales made this term are current; earlier ones unpaid are brought forward.
        $charges = OptionalFeeCharge::where('student_id', $studentId)->get();
        $chargeNow = function ($c) use ($session, $term) {
            return $c->year === $session && (!$term || self::chargeTerm($c) === $term);
        };
        $chargeLater = function ($c) use ($session, $term) {
            return $c->year > $session || ($c->year === $session && $term && self::chargeTerm($c) > $term);
        };
        $charges = $charges->reject($chargeLater);
        foreach ($charges->filter($chargeNow) as $c) {
            $current->push($line($c->label, $c->amount, $c->amt_paid));
        }

        $forward = $records->reject($isCurrent)
            ->sortBy(function ($pr) { return $pr->year.'-'.(int) $pr->payment->term; })
            ->map(function ($pr) use ($line, $termName) { return $line($pr->payment->title.' · '.$termName($pr), $pr->billAmount() - Money::r($pr->discount), $pr->amt_paid); })
            ->filter(function ($l) { return $l['balance'] != 0; })->values();
        foreach ($charges->reject($chargeNow)->sortBy(function ($c) { return $c->year.'-'.self::chargeTerm($c); }) as $c) {
            $group = OptionalFeeCharge::GROUPS[$c->group] ?? ucfirst($c->group);
            $name = $c->group === 'direct' ? $c->label : ($c->group === 'sales' ? $group.': '.$c->label : (strpos($c->label, $group) === 0 ? $c->label : $group.' ('.$c->label.')'));
            $l = $line($name.' · Term '.self::chargeTerm($c).' · '.str_replace('-', ' – ', $c->year), $c->amount, $c->amt_paid);
            if ($l['balance'] > 0) $forward->push($l);
        }

        // A term that has not started carries nothing forward yet: what is owed still belongs to this term.
        if ($term && $nowTerm && $term > $nowTerm) $forward = collect();

        $sum = function ($rows, $k) { return Money::r(collect($rows)->sum($k)); };
        $currentDue = $sum($current, 'balance');
        $forwardDue = $sum($forward, 'balance');

        // The bill parents see, item by item: each school fee item (its discount, paid, balance) and their
        // total, then each service and sale, then everything brought forward, and the total.
        $type = self::discountOf($studentId);
        $schoolNow = $records->filter($isCurrent)->filter(function ($pr) { return $pr->payment->student_category !== 'opening' && $pr->billAmount() > 0; });
        $table = self::itemisedRows($schoolNow, $term ? 'Term '.$term : $session, $type);
        foreach ($records->filter($isCurrent)->reject(function ($pr) use ($schoolNow) { return $schoolNow->contains('id', $pr->id); }) as $pr) {
            $l = $line($pr->payment->title, $pr->billAmount() - Money::r($pr->discount), $pr->amt_paid);
            if ($l['balance'] != 0) $table[] = $l;
        }
        $order = array_flip(array_keys(OptionalFeeCharge::GROUPS));
        foreach ($charges->filter($chargeNow)->sortBy(function ($c) use ($order) { return sprintf('%02d-%08d', $order[$c->group] ?? 99, $c->id); }) as $c) {
            $off = Money::r($c->discount);
            $table[] = $line($c->label, $c->amount, $c->amt_paid) + ($off > 0 ? ['gross' => Money::r($c->amount + $off), 'discount' => $off] : []);
        }
        // Unpaid bills from earlier terms and years, one line each: the item, its term and year.
        foreach ($forward as $l) {
            $table[] = $l + ['forward' => true];
        }

        $total = max(Money::r($currentDue + $forwardDue), 0.0);
        $once = $schoolNow->first(function ($pr) { return Money::r($pr->once_discount) > 0; });
        $early = $term && $term === $nowTerm ? EarlyPayment::offer(EarlyPayment::bills($studentId, $session, (int) $term), $type, $session, (int) $term) : null;

        return [
            'table' => $table,
            'early' => $early ? self::earlyLine($early, $total) : null,
            'itemised' => self::discountColumn($table, $type, $once),
            // A one-time discount (e.g. 5% early payment) on this term's bill, for the SMS.
            'once' => $once ? Money::r($once->once_discount) : null,
            'label' => ($term ? 'Term '.$term.' · ' : '').$session,
            'session' => $session,
            'term' => $term,
            'current' => ['lines' => $current, 'amount' => $sum($current, 'amount'), 'paid' => $sum($current, 'paid'), 'balance' => $currentDue],
            'forward' => ['lines' => $forward, 'total' => $forwardDue],
            // What is due never goes below 0; a credit left over is shown on its own.
            'total' => $total,
            'credit' => max(Money::r(-($currentDue + $forwardDue)), 0.0),
        ];
    }

    /**
     * What a student will owe for the term after ($year, $term), for the report card, from Fee setup
     * and the student's own bills (not typed in by hand):
     *   school fees for the next term (their class and category, less their discount; what is left to
     *   pay if already billed), plus their additional services' share for that term (feeding, bus, clubs),
     *   plus everything still unpaid up to and including ($year, $term). set = false when the next
     *   term's school fees are not in Fee setup yet.
     */
    /** The early payment part of a bill: what comes off, and the total by the date and after it. */
    protected static function earlyLine(array $offer, float $total): array
    {
        return ['by' => $offer['by'], 'off' => $offer['off'], 'total' => Money::r($total - $offer['off']), 'after' => $total];
    }

    /** The most a parent can pay now: what is due (less early payment), or with next term's school fees once next term's bills are out. */
    public static function mostPayable(StudentRecord $sr): float
    {
        $now = self::termInvoice((int) $sr->user_id);
        $next = NextBills::released() ? self::nextTermBill($sr) : null;

        return max($now['early'] ? $now['early']['total'] : $now['total'], $next ? $next['payable'] : 0.0);
    }

    /** Bill next term's school fees to one student now, so they can be paid early. Returns how many bills were made. */
    public static function billNextTerm(StudentRecord $sr): int
    {
        $year = Qs::getCurrentSession();
        [$nYear, $nTerm] = self::nextTerm($year, self::termNow($year));
        if ($sr->not_billed || $nYear !== $year) return 0;
        $made = 0;
        foreach (self::paymentsFor($sr, $year)->where('term', $nTerm) as $p) {
            $rec = PaymentRecord::firstOrCreate(['student_id' => $sr->user_id, 'payment_id' => $p->id, 'year' => $year]);
            if (!$rec->wasRecentlyCreated) continue;
            $rec->update(['ref_no' => mt_rand(100000, 99999999)]);
            $made++;
        }
        if ($made) self::applyDiscount($sr, $year);

        return $made;
    }

    /** Bill next term's services to one student now (paid early), as next term's bill shows them. Returns how many. */
    public static function billNextTermServices(StudentRecord $sr): int
    {
        $year = Qs::getCurrentSession();
        [$nYear, $nTerm] = self::nextTerm($year, self::termNow($year));
        if ($sr->not_billed || $nYear !== $year) return 0;
        if (OptionalFeeCharge::where(['student_id' => $sr->user_id, 'year' => $nYear, 'term' => $nTerm])->whereNotIn('group', ['sales', 'direct'])->exists()) return 0;
        $plan = self::plannedServices($sr, $nYear.':'.$nTerm) ?? (School::has('services_no_carry_over') ? null : self::carriedServices($sr->user_id, $year));
        if (!$plan) return 0;
        self::syncOptional($sr->user_id, $nYear, $plan, false, $nTerm);

        return OptionalFeeCharge::where(['student_id' => $sr->user_id, 'year' => $nYear, 'term' => $nTerm])->count();
    }

    /** Whether the bill shows a discount column: the discount type's name, true for a discount without a type, or null. */
    protected static function discountColumn(array $table, ?FeeDiscount $type, ?PaymentRecord $once = null)
    {
        if (!collect($table)->contains(function ($r) { return ($r['discount'] ?? 0) > 0; })) return null;

        $names = array_filter([optional($type)->name, $once ? FeeDiscount::where('id', $once->once_discount_id)->value('name') : null]);

        return $names ? implode(', ', $names) : true;
    }

    /** School fee bills item by item (amount, discount, paid, balance), then their total. */
    protected static function itemisedRows($records, string $label, ?FeeDiscount $d): array
    {
        $rows = [];
        foreach ($records as $pr) {
            [$items, $discount, $offs] = self::itemOffs($pr, $d);
            foreach (FinanceSummary::splitBill($items, $discount, Money::r($pr->amt_paid), $offs) as $i => [$name, $net, $paid]) {
                $gross = Money::r($items[$i][1]);
                $rows[] = ['label' => $name, 'gross' => $gross, 'discount' => Money::r($gross - $net), 'amount' => Money::r($net), 'paid' => Money::r($paid), 'balance' => Money::r($net - $paid), 'item' => true];
            }
        }
        if (!$rows) return [];
        $sum = ['label' => 'School fees · '.$label, 'subtotal' => true];
        foreach (['gross', 'discount', 'amount', 'paid', 'balance'] as $k) $sum[$k] = Money::r(array_sum(array_column($rows, $k)));
        $rows[] = $sum;

        return $rows;
    }

    /**
     * Next term's bill in the shape of termInvoice() (for sending at vacation): next term's school fees and
     * services from Fee setup, plus what is still owed. null when next term's fees are not in Fee setup yet.
     */
    public static function nextTermBill(StudentRecord $sr): ?array
    {
        if ($sr->not_billed) return null;
        $year = Qs::getCurrentSession();
        $n = self::nextTermFees($sr, $year, self::termNow($year));
        if (!$n['set']) return null;
        $owed = max(Money::r(self::termInvoice($sr->user_id)['total']), 0.0);
        $line = function ($label, $amount, $forward = false) { return ['label' => $label, 'amount' => $amount, 'paid' => 0.0, 'balance' => $amount] + ($forward ? ['forward' => true] : []); };
        $type = self::standingDiscount($sr->fee_discount_id);
        // Already billed for next term, or as it will be billed.
        $bills = EarlyPayment::bills((int) $sr->user_id, $n['year'], $n['term']);
        $billed = $bills->isNotEmpty();
        if (!$billed) {
            $bills = self::paymentsFor($sr, $n['year'])->where('term', $n['term'])->map(function ($p) use ($type) {
                return (new PaymentRecord(['discount' => $type ? $type->offFor($p) : 0, 'amt_paid' => 0]))->setRelation('payment', $p);
            })->values();
        }
        // School fees item by item (one line when they do not add up, e.g. a next-term-only discount).
        $table = self::itemisedRows($bills, $n['label'], $type);
        if (!$table || abs(end($table)['balance'] - Money::r($n['school'])) >= 0.01) $table = [$line('School fees · '.$n['label'], Money::r($n['school']))];
        // Each service by name (feeding, bus, activities), as it will be billed.
        foreach ($n['service_lines'] as [$label, $amount, $off]) if ($amount > 0 || $off > 0) $table[] = $line($label.' · '.$n['label'], Money::r($amount)) + ($off > 0 ? ['gross' => Money::r($amount + $off), 'discount' => $off] : []);
        // What is still owed, item by item with its term.
        if ($owed > 0) {
            $now = self::termInvoice((int) $sr->user_id);
            $when = str_replace('-', ' – ', $now['label']);
            $rows = [];
            foreach ($now['current']['lines'] as $l) if ($l['balance'] > 0) $rows[] = $line($l['label'].' · '.$when, Money::r($l['balance']), true);
            foreach ($now['forward']['lines'] as $l) if ($l['balance'] > 0) $rows[] = $line($l['label'], Money::r($l['balance']), true);
            $extra = Money::r(array_sum(array_column($rows, 'balance')) - $owed);
            if (!$rows || $extra < 0) $rows = [$line('Still owed', $owed, true)];
            elseif ($extra > 0) $rows[] = ['label' => 'Credit', 'amount' => 0.0, 'paid' => 0.0, 'balance' => -$extra, 'credit' => $extra, 'forward' => true];
            foreach ($rows as $r) $table[] = $r;
        }
        $current = Money::r($n['school'] + $n['services']);
        $early = $sr->next_discount_id ? null : EarlyPayment::offer($bills, $type, $n['year'], $n['term']);

        return ['table' => $table, 'early' => $early ? self::earlyLine($early, Money::r($current + $owed)) : null,
            // What can be paid before the term starts: what is owed and next term's whole bill.
            'payable' => Money::r($owed + ($early ? $early['school'] : $n['school']) + $n['services']), 'billed' => $billed,
            'itemised' => self::discountColumn($table, $type), 'label' => $n['label'], 'current' => ['balance' => $current], 'forward' => ['total' => $owed],
            'total' => Money::r($current + $owed), 'credit' => 0.0, 'next' => true];
    }

    public static function nextTermFees(StudentRecord $sr, string $year, int $term): array
    {
        $start = (int) substr($year, 0, 4);
        [$nYear, $nTerm] = $term < 3 ? [$year, $term + 1] : [($start + 1).'-'.($start + 2), 1];
        $nKey = $nYear.':'.$nTerm;
        $upTo = $year.':'.$term;

        // School fees: already billed for the next term, or from Fee setup.
        $records = PaymentRecord::where('student_id', $sr->user_id)->with('payment.items')->get()->filter(function ($pr) { return $pr->payment; });
        $billedNext = $records->filter(function ($pr) use ($nKey) { return $pr->year.':'.$pr->payment->term === $nKey; });
        if ($billedNext->isNotEmpty()) {
            $school = Money::r($billedNext->sum(function ($pr) { return max($pr->billAmount() - Money::r($pr->discount) - Money::r($pr->amt_paid), 0); }));
            $set = true;
        } else {
            $d = self::standingDiscount($sr->fee_discount_id);
            $once = $sr->next_discount_id ? FeeDiscount::find($sr->next_discount_id) : null;
            $fees = self::paymentsFor($sr, $nYear)->where('term', $nTerm);
            $school = Money::r($fees->sum(function ($p) use ($d) { return Money::r($p->amount) - ($d ? $d->offFor($p) : 0); }));
            // An early-payment (next term only) discount comes off the first of next term's fees.
            if ($once && !($d && $d->staff) && ($first = $fees->first(function ($p) use ($once) { return $once->offFor($p) > 0; }))) $school = Money::r(max($school - $once->offFor($first), 0));
            $set = $fees->isNotEmpty();
        }

        // Unpaid school fees up to this term.
        $owed = Money::r($records->filter(function ($pr) use ($upTo) { return $pr->year.':'.$pr->payment->term <= $upTo; })
            ->sum(function ($pr) { return max($pr->billAmount() - Money::r($pr->discount) - Money::r($pr->amt_paid), 0); }));

        // Services and sales: unpaid up to this term are owed; next term's services are billed when it
        // starts, so they are what the student takes now at the prices in Fee setup (or already billed).
        $services = 0;
        $serviceLines = [];
        $billedNextServices = false;
        foreach (OptionalFeeCharge::where('student_id', $sr->user_id)->get() as $c) {
            $k = $c->year.':'.self::chargeTerm($c);
            $due = max(Money::r($c->amount) - Money::r($c->amt_paid), 0);
            if ($k <= $upTo) $owed += $due;
            elseif ($k === $nKey && !in_array($c->group, ['sales', 'direct'], true)) {
                $services += $due;
                $serviceLines[] = [$c->label, $due, Money::r($c->discount), $c->group];
                $billedNextServices = true;
            }
        }
        if (!$billedNextServices) {
            $rows = self::chargesFromSelection(self::plannedServices($sr, $nKey) ?? self::carriedServices($sr->user_id, $year), $sr->user_id);
            $services = Money::r(collect($rows)->sum('amount'));
            $serviceLines = array_map(function ($r) { return [$r['label'], Money::r($r['amount']), Money::r($r['discount']), $r['group'] ?? 'direct']; }, $rows);
        }

        return [
            'label' => ['1st', '2nd', '3rd'][$nTerm - 1].' Term '.str_replace('-', ' – ', $nYear),
            'year' => $nYear, 'term' => $nTerm, 'set' => $set, 'school' => $school, 'services' => $services, 'service_lines' => $serviceLines, 'owed' => $owed,
            'total' => $school + $services + $owed,
        ];
    }

    /**
     * Apply one payment to everything the student owes, oldest first: earlier years and terms,
     * then this term's school fees, then additional services. Creates a receipt for each bill paid
     * and returns [['kind' => 'school'|'optional', 'id' => receipt id, 'label', 'amount']].
     */
    public static function applyPayment(int $studentId, float $amount, string $method, ?string $reference = null): array
    {
        return DB::transaction(function () use ($studentId, $amount, $method, $reference) { return self::applyToBills($studentId, $amount, $method, $reference); });
    }

    protected static function applyToBills(int $studentId, float $amount, string $method, ?string $reference): array
    {
        $left = Money::r($amount);
        $applied = [];

        $records = PaymentRecord::where('student_id', $studentId)->with('payment')->lockForUpdate()->get()
            ->filter(function ($pr) { return $pr->payment; })
            ->sortBy(function ($pr) { return $pr->year.'-'.(int) $pr->payment->term.'-'.str_pad($pr->id, 8, '0', STR_PAD_LEFT); });
        $charges = OptionalFeeCharge::where('student_id', $studentId)->orderBy('year')->orderBy('id')->lockForUpdate()->get();

        // Oldest first by year and term: school fees, then services of the same term.
        [$ty, $tt] = FinancePeriod::termOf(now());
        $nowYear = $ty.'-'.($ty + 1);
        $queue = [];
        foreach ($records as $pr) {
            $t = (int) $pr->payment->term;
            $queue[] = ['school', $pr->year, $pr->year === $nowYear && $t > $tt ? 10 + $t : $t, $pr];
        }
        foreach ($charges as $c) $queue[] = ['optional', $c->year, self::chargeTerm($c), $c];
        usort($queue, function ($a, $b) { return [$a[1], $a[2]] <=> [$b[1], $b[2]]; });

        foreach ($queue as [$kind, , , $bill]) {
            if ($left <= 0) break;
            if ($kind === 'school') {
                // Money that completes the term's reduced school fees by the date gets the early payment discount first.
                if ($bill->payment->term) EarlyPayment::award($studentId, $bill->year, (int) $bill->payment->term, $left, now());
                $bill->refresh();
                $owed = Money::r(max($bill->billAmount() - $bill->discount - $bill->amt_paid, 0));
                if ($owed <= 0) continue;
                $pay = min($owed, $left);
                $paid = Money::r($bill->amt_paid + $pay);
                $balance = Money::r($bill->billAmount() - $bill->discount - $paid);
                $bill->update(['amt_paid' => $paid, 'balance' => max($balance, 0), 'paid' => $balance <= 0 ? 1 : 0]);
                $r = \App\Models\Receipt::create(['pr_id' => $bill->id, 'amt_paid' => $pay, 'balance' => max($balance, 0), 'year' => $bill->year, 'method' => $method, 'reference' => $reference]);
                $applied[] = ['kind' => 'school', 'id' => $r->id, 'label' => $bill->payment->title.' ('.$bill->year.')', 'amount' => $pay];
            } else {
                $owed = Money::r(max($bill->amount - $bill->amt_paid, 0));
                if ($owed <= 0) continue;
                $pay = min($owed, $left);
                $bill->update(['amt_paid' => Money::r($bill->amt_paid + $pay)]);
                $r = \App\Models\OptionalFeeReceipt::create(['charge_id' => $bill->id, 'amt_paid' => $pay, 'balance' => $bill->fresh()->balance, 'year' => $bill->year, 'method' => $method, 'reference' => $reference]);
                $applied[] = ['kind' => 'optional', 'id' => $r->id, 'label' => $bill->label.' ('.$bill->year.')', 'amount' => $pay];
            }
            $left = Money::r($left - $pay);
        }

        // What is left goes to next term's bill (school fees, then services), once next term's bills are out.
        if ($left > 0 && NextBills::released() && ($sr = StudentRecord::where(['user_id' => $studentId, 'grad' => 0])->first())
            && (self::billNextTerm($sr) || self::billNextTermServices($sr))) {
            return array_merge($applied, self::applyToBills($studentId, $left, $method, $reference));
        }

        if ($applied) {
            ClearEnroll::studentChanged($studentId, Money::r($amount - $left), $reference ?: $method);
        }

        return $applied;
    }
}
