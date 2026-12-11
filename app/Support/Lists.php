<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Dropdown lists the school edits itself (Administration → System → Dropdown lists).
 * Report card lists (conduct, interests, remarks, preschool ratings) belong to each report design: see ReportTemplate.
 */
class Lists
{
    /** group => [label, [key => label]] */
    const GROUPS = [
        'finance' => ['Finance', ['fee_items' => 'Fee breakdown items', 'trading_items' => 'Fee items sold as trading', 'income_categories' => 'Income categories', 'expense_categories' => 'Expense categories', 'payment_methods' => 'Payment methods', 'inventory_categories' => 'Sales item categories']],
        'timetable' => ['Timetables', ['break_names' => 'Breaks and activities']],
        'staff' => ['Staff', ['job_titles' => 'Job titles']],
    ];

    const DEFAULTS = [
        'fee_items' => ['Tuition', 'Medicals', 'Maintenance', 'P.T.A', 'Toiletries', 'Uniform', 'ID card', 'Admission form', 'Books'],
        'income_categories' => ['Capital injection', 'Donation', 'Grant', 'Uniform & book sales', 'Other income'],
        'trading_items' => ['Uniform Package', 'Uniform', 'Books and Stationery', 'Uniforms & Store Items'],
        'expense_categories' => ['Salaries', 'Utilities', 'Rent', 'Food supplies', 'Transport & fuel', 'Maintenance & repairs', 'Stationery', 'Bank charges', 'Trading purchases', 'Other expense'],
        'payment_methods' => ['Cash', 'Mobile payment', 'Bank transfer', 'Cheque', 'Other'],
        'break_names' => ['Break', 'First break', 'Second break', 'Lunch', 'Registration', 'Assembly', 'Worship', 'Sports', 'Club activities'],
        'inventory_categories' => ['Uniform', 'Books & stationery', 'Accessories', 'Other'],
        'job_titles' => [],
    ];

    public static function keys(): array
    {
        return collect(self::GROUPS)->flatMap(function ($g) { return array_keys($g[1]); })->all();
    }

    public static function get(string $key): array
    {
        $saved = SchoolConfig::get('list.'.$key);
        if (is_array($saved)) return $saved;

        // First time: the standard list plus what the school has already typed.
        $used = [];
        if ($key === 'income_categories' || $key === 'expense_categories') {
            $used = DB::table('finance_transactions')->where('type', $key === 'income_categories' ? 'income' : 'expense')->distinct()->orderBy('category')->pluck('category')->all();
        } elseif ($key === 'inventory_categories') {
            $used = DB::table('inventory_items')->distinct()->orderBy('category')->pluck('category')->all();
        } elseif ($key === 'fee_items') {
            // The school's own item names, one spelling each (the one used most), in place of the standard list.
            $used = DB::table('payment_items')->select('name', DB::raw('count(*) as n'))->groupBy('name')->orderByDesc('n')->get()
                ->groupBy(function ($r) { return FinanceSummary::itemKey($r->name); })->map(function ($g) { return $g->first()->name; })->sort()->values()->all();
            if ($used) return self::clean($used);
        } elseif ($key === 'job_titles') {
            $used = DB::table('staff_records')->whereNotNull('job_title')->where('job_title', '!=', '')->distinct()->orderBy('job_title')->pluck('job_title')->all();
        }

        return self::clean(array_merge(self::DEFAULTS[$key] ?? [], $used));
    }

    public static function set(string $key, array $items): void
    {
        SchoolConfig::set('list.'.$key, self::clean($items));
    }

    /** Something typed that is not in the list yet is kept for next time. */
    public static function add(string $key, ?string $value): void
    {
        $value = trim((string) $value);
        if ($value === '') return;
        $items = self::get($key);
        foreach ($items as $i) if (mb_strtolower($i) === mb_strtolower($value)) return;
        $items[] = $value;
        self::set($key, $items);
    }

    /** Trimmed, no blanks, no repeats (ignoring case), at most 200. */
    public static function clean(array $items, int $max = 120): array
    {
        $out = [];
        foreach ($items as $i) {
            $i = mb_substr(trim(preg_replace('/\s+/', ' ', (string) $i)), 0, $max);
            if ($i !== '' && !in_array(mb_strtolower($i), array_map('mb_strtolower', $out), true)) $out[] = $i;
        }

        return array_slice($out, 0, 200);
    }
}
