<?php

namespace App\Models;

use App\Support\Fees;
use App\Support\Money;
use Eloquent;

/**
 * Discount on tuition: a percentage (e.g. "3rd child", 50%) or a fixed amount (GHS 43.00).
 * "Except P.T.A" discounts (staff children) come off every school fee item but the P.T.A dues.
 * "Next term only" discounts (e.g. 5% early payment) come off the student's next term's tuition once.
 */
class FeeDiscount extends Eloquent
{
    protected $fillable = ['name', 'kind', 'percent', 'amount', 'next_term_only', 'except_pta', 'active'];

    protected $casts = ['active' => 'boolean', 'next_term_only' => 'boolean', 'except_pta' => 'boolean', 'percent' => 'float', 'amount' => 'float'];

    /** The part of a fee this discount comes off: its tuition, or everything except P.T.A dues. */
    public function baseFor(Payment $p): float
    {
        return $this->except_pta ? Fees::exceptPtaBase($p) : Fees::tuitionBase($p);
    }

    /** How much comes off a bill for this fee (never more than the part it applies to). */
    public function offFor(Payment $p): float
    {
        $base = $this->baseFor($p);
        if ($base <= 0) return 0.0;
        $off = $this->kind === 'fixed' ? Money::r($this->amount) : Money::r($base * $this->percent / 100);

        return min($off, $base);
    }

    /** "50%", "5% next term", "GHS 43.00". */
    public function label(): string
    {
        $v = $this->kind === 'fixed' ? 'GHS '.Money::fmt($this->amount) : rtrim(rtrim(number_format($this->percent, 2), '0'), '.').'%';

        return $v.($this->except_pta ? ' except PTA' : '').($this->next_term_only ? ' next term' : '');
    }
}
