<?php

namespace App\Models;

use App\Support\Fees;
use App\Support\Money;
use Eloquent;

/**
 * A discount type: a percentage off each fee item, service or shop item it covers (rates), or, for older types,
 * a fixed amount off tuition. One type can be the staff children's: it goes with "Staff child" on the student and
 * gives an itemised bill. "Next term only" types (older) come off the student's next term's tuition once.
 */
class FeeDiscount extends Eloquent
{
    /** What a discount can cover: [group => [key => label]]. */
    const ITEMS = [
        'School fees' => ['tuition' => 'Tuition', 'extracurricular' => 'Extra-curricular', 'medical' => 'Medical', 'toiletries' => 'Toiletries',
            'maintenance' => 'Maintenance', 'pta' => 'P.T.A dues', 'mock' => 'Mock fees', 'admission' => 'Admission and other items'],
        'Services' => ['feeding' => 'Feeding', 'bus' => 'Bus', 'clubs' => 'Clubs and activities'],
        'Shop' => ['books' => 'Books and stationery', 'uniforms' => 'Uniforms'],
    ];

    protected $fillable = ['name', 'kind', 'percent', 'rates', 'amount', 'next_term_only', 'staff', 'active'];

    protected $casts = ['active' => 'boolean', 'next_term_only' => 'boolean', 'staff' => 'boolean', 'percent' => 'float', 'rates' => 'array', 'amount' => 'float'];

    /** Which item a school fee line is, however it is typed ("P.T,A", "MEDICALS", "Extra - Curricular fee"). */
    public static function itemKey(string $name): string
    {
        $n = preg_replace('/[^A-Z]/', '', strtoupper($name));
        if (preg_match('/^(PTA|PARENTTEACHER)/', $n)) return 'pta';
        foreach (['TUITION' => 'tuition', 'EXTRACURRICULAR' => 'extracurricular', 'MEDIC' => 'medical', 'TOILETR' => 'toiletries', 'MAINTENANCE' => 'maintenance', 'MOCK' => 'mock'] as $word => $key) {
            if (strpos($n, $word) !== false) return $key;
        }

        return 'admission';
    }

    /** A shop item's key from its category, or null when no discount covers it. */
    public static function shopKey(?string $category): ?string
    {
        if (preg_match('/book|station/i', (string) $category)) return 'books';

        return preg_match('/uniform/i', (string) $category) ? 'uniforms' : null;
    }

    /** [item key => percent] */
    public function rateList(): array
    {
        if ($this->kind === 'fixed') return [];

        return array_filter(array_map('floatval', $this->rates ?: ['tuition' => $this->percent]));
    }

    /** What comes off an amount charged for this item. */
    public function offOn(?string $key, float $amount): float
    {
        return $key && $amount > 0 ? Money::r($amount * min($this->rateList()[$key] ?? 0, 100) / 100) : 0.0;
    }

    /** The same for a service or shop sale. A service already priced for staff children is not reduced again. */
    public function offService(?string $key, string $label, float $amount): float
    {
        return $this->staff && stripos($label, 'staff') !== false ? 0.0 : $this->offOn($key, $amount);
    }

    /** How much comes off a bill for this school fee. */
    public function offFor(Payment $p): float
    {
        if ($p->student_category === 'opening') return 0.0;
        if ($this->kind === 'fixed') return min(Money::r($this->amount), Fees::tuitionBase($p));
        $p->loadMissing('items');
        if ($p->items->isEmpty()) return $this->offOn('tuition', Money::r($p->amount));

        return Money::r($p->items->sum(function ($i) { return $this->offOn(self::itemKey($i->name), Money::r($i->amount)); }));
    }

    /** "50%", "5% next term", "GHS 43.00". */
    public function label(): string
    {
        $rates = $this->rateList();
        $v = $this->kind === 'fixed' ? 'GHS '.Money::fmt($this->amount) : self::percentText($rates ? max($rates) : 0);

        return $v.($this->next_term_only ? ' next term' : '');
    }

    public static function percentText(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2), '0'), '.').'%';
    }

    /** What it covers, the same rates together: [['rate' => '50%', 'items' => ['Feeding', …]], …], highest first. */
    public function summary(): array
    {
        if ($this->kind === 'fixed') return [['rate' => 'GHS '.Money::fmt($this->amount), 'items' => ['Tuition']]];
        $names = array_merge(...array_values(self::ITEMS));
        $out = [];
        foreach ($names as $key => $name) {
            $r = $this->rateList()[$key] ?? 0;
            if ($r > 0) $out[(string) $r][] = $name;
        }
        krsort($out, SORT_NUMERIC);

        return collect($out)->map(function ($items, $r) { return ['rate' => self::percentText((float) $r), 'items' => $items]; })->values()->all();
    }
}
