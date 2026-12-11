<?php

namespace Tests\Feature;

use App\Helpers\Qs;
use App\Models\InventoryItem;
use App\Models\Payment;
use App\Support\FinanceSummary;
use App\Support\Lists;
use App\Support\TermSelection;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Trading: uniforms and books bought and sold show as their own source in the ledger and trial balance. */
class TradingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        \App\Support\SchoolConfig::flush();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        \App\Support\SchoolConfig::flush();
        parent::tearDown();
    }

    public function testUniformShareOfAPaymentIsTradingAndTheTrialBalanceStillBalances()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        $this->actingAs($admin);
        Lists::set('trading_items', ['Uniform Package']);
        $year = Qs::getCurrentSession();
        $sid = DB::table('student_records')->value('user_id');
        $fee = Payment::create(['title' => 'Admission T', 'amount' => 1000, 'year' => $year, 'term' => 1, 'ref_no' => 'T'.mt_rand(), 'student_category' => 'new']);
        $fee->items()->create(['name' => 'Tuition', 'amount' => 800, 'sort' => 0]);
        $fee->items()->create(['name' => 'Uniform package', 'amount' => 200, 'sort' => 1]);
        $pr = DB::table('payment_records')->insertGetId(['payment_id' => $fee->id, 'student_id' => $sid, 'year' => $year, 'ref_no' => 'R'.mt_rand(), 'amount' => 1000, 'discount' => 0, 'amt_paid' => 500, 'balance' => 500, 'paid' => 0]);
        $day = '2099-01-15';
        $rid = DB::table('receipts')->insertGetId(['pr_id' => $pr, 'amt_paid' => 500, 'balance' => 500, 'year' => $year, 'paid_on' => $day, 'method' => 'Cash', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('finance_transactions')->insert(['type' => 'expense', 'category' => FinanceSummary::TRADING_PURCHASES, 'amount' => 60, 'date' => $day, 'method' => 'Cash', 'created_at' => now(), 'updated_at' => now()]);

        [$y] = \App\Support\FinancePeriod::termOf(\Carbon\Carbon::parse($day));
        $sel = TermSelection::of([$y.'-'.($y + 1).':'.\App\Support\FinancePeriod::termOf(\Carbon\Carbon::parse($day))[1]]);

        // Ledger: the receipt is shared 80 / 20 between school fees and trading, adding up to the payment.
        $rows = collect(FinanceSummary::ledger($sel)['rows'])->filter(function ($r) use ($rid) { return strpos($r['key'], 's'.$rid) === 0; });
        $this->assertEqualsWithDelta(500, $rows->sum('amount'), 0.001);
        $this->assertEqualsWithDelta(100, $rows->firstWhere('source', FinanceSummary::TRADING)['amount'], 0.001);
        $this->assertEqualsWithDelta(400, $rows->firstWhere('source', 'School fees')['amount'], 0.001);

        // Trial balance: Trading group, still balanced.
        $tb = FinanceSummary::trialBalance($sel);
        $this->assertEqualsWithDelta($tb['debit'], $tb['credit'], 0.001);
        $byName = collect($tb['rows'])->where('group', FinanceSummary::TRADING)->keyBy('name');
        $this->assertEqualsWithDelta(100, $byName['Sales: uniforms and books on bills']['credit'], 0.001);
        $this->assertEqualsWithDelta(60, $byName['Purchases']['debit'], 0.001);

        // Trading page.
        $this->get(route('finance.trading').'?periods='.$sel->keys[0])->assertOk();
        $t = FinanceSummary::trading($sel);
        $this->assertEqualsWithDelta(100, $t['lines'][1]['received'], 0.001);
        $this->assertEqualsWithDelta(60, $t['purchases'], 0.001);
    }

    public function testOnlyAnUnusedItemCanBeDeleted()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        $unused = InventoryItem::create(['name' => 'Unused', 'category' => 'Other', 'price' => 10, 'stock' => 0]);
        $used = InventoryItem::create(['name' => 'Used', 'category' => 'Other', 'price' => 10, 'stock' => 5]);
        DB::table('stock_movements')->insert(['item_id' => $used->id, 'qty' => 5, 'type' => 'restock', 'date' => now()->toDateString()]);

        $this->actingAs($admin)->delete(route('finance.sales.items.destroy', $unused->id));
        $this->actingAs($admin)->delete(route('finance.sales.items.destroy', $used->id));
        $this->assertNull(InventoryItem::find($unused->id));
        $this->assertNotNull(InventoryItem::find($used->id));
    }
}
