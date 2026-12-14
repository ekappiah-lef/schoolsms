<?php

namespace App\Models;

use Eloquent;

class OptionalFeeCharge extends Eloquent
{
    public const GROUPS = ['feeding' => 'Feeding', 'bus' => 'Bus', 'extracurricular' => 'Extra-curricular', 'sales' => 'Sales', 'direct' => 'Direct bill'];

    protected $fillable = ['student_id', 'year', 'term', 'group', 'label', 'fee_option_id', 'bus_route_id', 'bus_direction', 'inventory_item_id', 'qty', 'handed_down_from', 'amount', 'discount', 'amt_paid', 'stopped'];

    // Money: cedis with pesewas. amount is what the student is charged, after its discount.
    protected $casts = ['amount' => 'float', 'discount' => 'float', 'amt_paid' => 'float'];

    public function receipts()
    {
        return $this->hasMany(OptionalFeeReceipt::class, 'charge_id');
    }

    public function getBalanceAttribute(): float
    {
        return \App\Support\Money::r(max($this->amount - $this->amt_paid, 0));
    }
}
