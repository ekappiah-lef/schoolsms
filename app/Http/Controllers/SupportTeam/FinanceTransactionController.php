<?php

namespace App\Http\Controllers\SupportTeam;

use App\Support\Money;
use App\Helpers\Qs;
use App\Helpers\Ui;
use App\Http\Controllers\Controller;
use App\Models\FinanceTransaction;
use App\Support\TermSelection;
use App\Support\FinanceLog;
use App\Support\FinanceSummary;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/** Income (capital injections, donations, other) and expenses outside student fees. */
class FinanceTransactionController extends Controller
{
    /** Suggested categories; any other text can be typed. */
    public const CATEGORIES = [
        'income' => ['Capital injection', 'Donation', 'Grant', 'Uniform & book sales', 'Other income'],
        'expense' => ['Salaries', 'Utilities', 'Rent', 'Food supplies', 'Transport & fuel', 'Maintenance & repairs', 'Stationery', 'Bank charges', 'Other expense'],
    ];

    public function __construct()
    {
        $this->middleware('teamAccount');
    }

    public function index(Request $req)
    {
        return Inertia::render('Finance/Transactions', $this->pageProps(null, TermSelection::fromRequest($req)));
    }

    public function edit($id)
    {
        $t = FinanceTransaction::findOrFail($id);

        return Inertia::render('Finance/Transactions', $this->pageProps([
            'type' => $t->type,
            'category' => $t->category,
            'amount' => (string) $t->amount,
            'date' => $t->date->toDateString(),
            'method' => $t->method ?? '',
            'reference' => $t->reference ?? '',
            'description' => $t->description ?? '',
            'url' => route('finance.transactions.update', Qs::hash($t->id)),
        ]));
    }

    public function store(Request $req)
    {
        FinanceTransaction::create($this->validated($req, null) + ['recorded_by' => Auth::id()]);

        return Qs::jsonStoreOk();
    }

    public function update(Request $req, $id)
    {
        $t = FinanceTransaction::findOrFail($id);
        $fields = ['type', 'category', 'amount', 'date', 'method', 'reference', 'description'];
        $before = self::snapshot($t, $fields);
        $data = $this->validated($req, $t);
        // The change and its line in the audit trail are saved together, or not at all.
        \DB::transaction(function () use ($t, $data, $before, $fields) {
            $t->update($data);
            $after = self::snapshot($t->fresh(), $fields);
            if ($before != $after) {
                FinanceLog::add('update_entry', 'finance_transaction', $t->id, ['amount' => \App\Support\Money::r($t->amount), 'before' => $before, 'after' => $after]);
            }
        });

        return Qs::jsonUpdateOk();
    }

    public function destroy($id)
    {
        // Entries stay on record: only an admin or super admin may delete one (not accountants).
        if (!Qs::userIsSuperAdmin()) {
            return back()->with('flash_danger', 'Only the super admin can delete income or expense entries.');
        }
        $t = FinanceTransaction::findOrFail($id);
        FinanceLog::add('delete_entry', 'finance_transaction', $t->id, ['amount' => \App\Support\Money::r($t->amount),
            'before' => self::snapshot($t, ['type', 'category', 'amount', 'date', 'method', 'reference', 'description', 'recorded_by'])]);
        $t->delete();

        return back()->with('flash_success', __('msg.del_ok'));
    }

    /** Expense voucher (or income receipt) to print or download. */
    public function voucher($id)
    {
        return view('receipts.voucher', ['v' => self::voucherData(FinanceTransaction::with('recorder')->findOrFail($id)), 'pdf' => false]);
    }

    public function voucherPdf($id)
    {
        $v = self::voucherData(FinanceTransaction::with('recorder')->findOrFail($id));

        return \PDF::loadView('receipts.voucher', ['v' => $v, 'pdf' => true])->setPaper('a5', 'portrait')->download($v['number'].'.pdf');
    }

    protected static function voucherData(FinanceTransaction $t): array
    {
        $logo = Qs::getSetting('logo');
        $logoPath = $logo && preg_match('#/storage/(.+)$#', $logo, $m) ? public_path('storage/'.ltrim(preg_replace('#/{2,}#', '/', $m[1]), '/')) : null;

        return [
            'type' => $t->type,
            'number' => ($t->type === 'expense' ? 'PV-' : 'IN-').str_pad($t->id, 6, '0', STR_PAD_LEFT),
            'date' => $t->date,
            'category' => $t->category,
            'description' => $t->description,
            'amount' => Money::r($t->amount),
            'method' => $t->method,
            'reference' => $t->reference,
            'by' => optional($t->recorder)->name,
            'pdf_url' => route('finance.transactions.voucher_pdf', Qs::hash($t->id)),
            'school' => [
                'name' => Qs::getSystemName(),
                'address' => Qs::getSetting('address'),
                'phone' => Qs::getSetting('phone'),
                'email' => Qs::getSetting('system_email'),
                'logo_url' => Qs::localAsset($logo),
                'logo_path' => $logoPath && is_file($logoPath) && extension_loaded('gd') ? $logoPath : null,
            ],
        ];
    }

    protected function validated(Request $req, ?FinanceTransaction $t): array
    {
        $d = $req->validate([
            'type' => 'required|in:income,expense',
            'category' => 'required|string|max:60',
            'amount' => 'required|'.Money::rule().'|min:0.01',
            'date' => 'required|date_format:Y-m-d|before_or_equal:today',
            'method' => 'nullable|string|max:30',
            'reference' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:255',
        ]);
        // Categories come from Dropdown lists only (an old entry may keep the category it already has).
        $list = \App\Support\Lists::get($d['type'] === 'income' ? 'income_categories' : 'expense_categories');
        $kept = $t && $t->type === $d['type'] && $t->category === $d['category'];
        if (!$kept && !in_array($d['category'], $list, true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['category' => 'Choose a category from the list.']);
        }
        \App\Support\Lists::add('payment_methods', $d['method'] ?? null);

        return $d;
    }

    protected static function snapshot(FinanceTransaction $t, array $fields): array
    {
        return collect($fields)->mapWithKeys(function ($f) use ($t) {
            $v = $t->{$f};
            return [$f => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : ($f === 'amount' ? (int) $v : $v)];
        })->all();
    }

    protected function pageProps($editing = null, ?TermSelection $sel = null): array
    {
        $sel = $sel ?: TermSelection::fromRequest(request());
        $rows = $sel->apply(FinanceTransaction::with('recorder'), 'date', true)->orderByDesc('date')->orderByDesc('id')->get();
        $cf = FinanceSummary::cashflow($sel);

        return [
            'session' => Qs::getCurrentSession(),
            'categories' => ['income' => \App\Support\Lists::get('income_categories'), 'expense' => \App\Support\Lists::get('expense_categories')],
            'methods' => \App\Support\Lists::get('payment_methods'),
            // The chosen terms only, each starting from zero: all money received (fees included), expenses, balance.
            'totals' => ['received' => $cf['income'], 'fees' => $cf['fees'], 'other' => $cf['otherIncome'], 'expenses' => $cf['expenses'], 'balance' => $cf['net']],
            'selection' => $sel->toArray(),
            'transactions' => $rows->map(function ($t) {
                $hash = Qs::hash($t->id);
                return [
                    'id' => $hash,
                    'type' => $t->type,
                    'category' => $t->category,
                    'amount' => \App\Support\Money::r($t->amount),
                    'date' => $t->date->toDateString(),
                    'method' => $t->method,
                    'reference' => $t->reference,
                    'description' => $t->description,
                    'by' => optional($t->recorder)->name,
                    'urls' => array_filter(['edit' => route('finance.transactions.edit', $hash), 'voucher' => route('finance.transactions.voucher', $hash), 'destroy' => Qs::userIsSuperAdmin() ? route('finance.transactions.destroy', $hash) : null]),
                ];
            })->values(),
            'editing' => $editing,
            'urls' => ['store' => route('finance.transactions.store'), 'index' => route('finance.transactions'), 'dashboard' => route('finance.dashboard')],
        ];
    }
}
