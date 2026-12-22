<?php

namespace App\Support;

use App\Models\FeeDiscount;
use App\Models\PaymentRecord;
use App\Models\StudentRecord;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Early payment: a percentage off what a student still pays for tuition, for one term, when all of that term's
 * school fees are paid by the date set (Finance configuration). Nothing is chosen per student: it comes off by
 * itself with the payment that completes the reduced amount, judged by the date paid, and goes back on when the
 * payments are reversed. payment_records.early_discount is the part of the bill's discount it gave.
 */
class EarlyPayment
{
    /** ['year', 'term', 'percent', 'pay_by'] or null when it is not set. */
    public static function setting(): ?array
    {
        $s = json_decode((string) DB::table('settings')->where('type', 'early_payment')->value('description'), true);

        return is_array($s) && ($s['percent'] ?? 0) > 0 && !empty($s['pay_by']) ? $s : null;
    }

    public static function save(?array $s): void
    {
        DB::table('settings')->updateOrInsert(['type' => 'early_payment'], ['description' => $s ? json_encode($s) : '']);
    }

    /** The setting when it is for this term and still open on the date. */
    protected static function open(string $year, int $term, ?Carbon $on = null): ?array
    {
        $s = self::setting();

        return $s && $s['year'] === $year && (int) $s['term'] === $term && ($on ?: now())->toDateString() <= $s['pay_by'] ? $s : null;
    }

    /** A student's school fee bills for a term. */
    public static function bills(int $studentId, string $year, int $term, bool $lock = false): Collection
    {
        return PaymentRecord::where(['student_id' => $studentId, 'year' => $year])->when($lock, function ($q) { $q->lockForUpdate(); })->with('payment.items')->orderBy('id')->get()
            ->filter(function ($pr) use ($term) { return $pr->payment && (int) $pr->payment->term === $term && $pr->payment->student_category !== 'opening' && $pr->billAmount() > 0; })->values();
    }

    protected static function owed(Collection $bills): float
    {
        return Money::r($bills->sum(function ($pr) { return max($pr->billAmount() - Money::r($pr->discount) - Money::r($pr->amt_paid), 0); }));
    }

    /** What early payment takes off these bills (nothing once it, or a one-time discount, has been given). */
    protected static function off(Collection $bills, ?FeeDiscount $d, float $percent): float
    {
        if ($bills->contains(function ($pr) { return Money::r($pr->early_discount) > 0 || Money::r($pr->once_discount) > 0; })) return 0.0;
        $tuition = $bills->sum(function ($pr) use ($d) { return Fees::tuitionLeft($pr, $d); });

        return min(Money::r($tuition * $percent / 100), self::owed($bills));
    }

    /**
     * For a bill, while it can still be used: ['by' => '8 January', 'date', 'off', 'school' => the school fees if
     * paid by then]. $bills may be bills not raised yet.
     */
    public static function offer(Collection $bills, ?FeeDiscount $d, string $year, int $term): ?array
    {
        $s = self::open($year, $term);
        $off = $s ? self::off($bills, $d, (float) $s['percent']) : 0.0;
        if ($off <= 0) return null;

        return ['by' => Carbon::parse($s['pay_by'])->format('j F'), 'date' => $s['pay_by'], 'off' => $off, 'school' => Money::r(self::owed($bills) - $off)];
    }

    /** Give the discount if this money, paid on this date, completes the reduced school fees. Runs inside the payment's transaction. */
    public static function award(int $studentId, string $year, int $term, float $adding, Carbon $on): bool
    {
        $s = self::open($year, $term, $on);
        if (!$s) return false;
        $bills = self::bills($studentId, $year, $term, true);
        $off = self::off($bills, Fees::discountOf($studentId), (float) $s['percent']);
        if ($off <= 0) return false;
        $net = Money::r($bills->sum(function ($pr) { return $pr->billAmount() - Money::r($pr->discount); }));
        $paid = Money::r(DB::table('receipts')->whereIn('pr_id', $bills->pluck('id'))->whereRaw('coalesce(paid_on, date(created_at)) <= ?', [$s['pay_by']])->sum('amt_paid'));
        if (Money::r($paid + $adding) < Money::r($net - $off)) return false;

        // On the tuition first, never more than a bill still owes.
        $left = $off;
        foreach ($bills->sortByDesc(function ($pr) { return Fees::tuitionBase($pr->payment); }) as $pr) {
            $cut = min($left, self::owed(collect([$pr])));
            if ($cut <= 0) continue;
            self::put($pr, Money::r($pr->discount + $cut), Money::r($cut));
            $left = Money::r($left - $cut);
        }

        return true;
    }

    /** The payments of a bill were reversed: its term goes back to the full price. */
    public static function revoke(int $studentId, string $year, int $term): void
    {
        foreach (self::bills($studentId, $year, $term, true) as $pr) {
            $early = Money::r($pr->early_discount);
            if ($early > 0) self::put($pr, Money::r(max($pr->discount - $early, 0)), 0.0);
        }
    }

    protected static function put(PaymentRecord $pr, float $discount, float $early): void
    {
        $bal = Money::r($pr->billAmount() - $discount - Money::r($pr->amt_paid));
        $pr->update(['discount' => $discount, 'early_discount' => $early, 'balance' => max($bal, 0), 'paid' => $bal <= 0 ? 1 : 0]);
    }
}
