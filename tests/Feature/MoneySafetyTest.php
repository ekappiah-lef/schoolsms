<?php

namespace Tests\Feature;

use App\Helpers\Qs;
use App\Models\FeeDiscount;
use App\Models\Payment;
use App\Models\PaymentRecord;
use App\Support\Fees;
use App\Support\Money;
use App\Support\SchoolConfig;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Payments, cancelled bills, services and marks: nothing is lost, doubled or blanked. */
class MoneySafetyTest extends TestCase
{
    const STAFF = ['tuition' => 100, 'extracurricular' => 100, 'medical' => 100, 'toiletries' => 100, 'maintenance' => 100, 'mock' => 100, 'admission' => 100, 'feeding' => 50];

    private $sr;
    private $t1;
    private $third;

    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        $year = Qs::getCurrentSession();
        Carbon::setTestNow(substr($year, 0, 4).'-12-14 09:00:00');
        DB::table('school_terms')->delete();
        $class = DB::table('my_classes')->insertGetId(['name' => 'Discount class', 'class_type_id' => DB::table('class_types')->value('id')]);
        $section = DB::table('sections')->insertGetId(['name' => 'A', 'my_class_id' => $class, 'active' => 0]);
        $u = User::where('user_type', 'teacher')->first()->replicate();
        $u->fill(['name' => 'Discount Pupil', 'email' => 'safety-pupil@example.test', 'username' => 'safety-pupil', 'user_type' => 'student']);
        $u->code = 'SAFEPUPIL';
        $u->save();
        $row = (array) DB::table('student_records')->first();
        unset($row['id']);
        $id = DB::table('student_records')->insertGetId(array_merge($row, ['user_id' => $u->id, 'my_class_id' => $class, 'section_id' => $section, 'session' => $year, 'grad' => 0,
            'status' => 'active', 'adm_no' => 'SAFE-1', 'fee_discount_id' => null, 'next_discount_id' => null, 'not_billed' => 0, 'staff_child' => 0]));
        $this->sr = \App\Models\StudentRecord::find($id);
        Payment::whereNull('my_class_id')->where('year', $year)->delete();
        foreach ([1 => 1000, 2 => 1200] as $term => $tuition) {
            $p = Payment::create(['title' => "Term $term fees", 'amount' => $tuition + 300, 'student_category' => 'all', 'my_class_id' => $class, 'year' => $year, 'term' => $term, 'ref_no' => "DISC$term"]);
            $p->items()->create(['name' => 'Tuition Fee', 'amount' => $tuition, 'sort' => 0]);
            $p->items()->create(['name' => 'Medical', 'amount' => 300, 'sort' => 1]);
            if ($term === 1) $this->t1 = $p;
        }
        $this->third = FeeDiscount::create(['name' => 'Third child safety', 'kind' => 'percent', 'percent' => 50, 'next_term_only' => false, 'active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::rollBack();
        SchoolConfig::flush();
        \App\Support\SchoolCalendar::forget();   // term dates set by a test do not carry into the next
        parent::tearDown();
    }

    private function bill(float $discount, bool $fixed): PaymentRecord
    {
        return PaymentRecord::create(['student_id' => $this->sr->user_id, 'payment_id' => $this->t1->id, 'year' => $this->t1->year, 'discount' => $discount,
            'discount_fixed' => $fixed, 'amt_paid' => 1300 - $discount, 'balance' => 0, 'paid' => 1]);
    }

    private function as(string $type)
    {
        return $this->actingAs(User::where('user_type', $type)->first());
    }

    private function unpaid(float $discount = 0, bool $fixed = false, ?float $amount = null): PaymentRecord
    {
        $gross = $amount ?? 1300;

        return PaymentRecord::create(['student_id' => $this->sr->user_id, 'payment_id' => $this->t1->id, 'year' => $this->t1->year, 'amount' => $amount, 'discount' => $discount,
            'discount_fixed' => $fixed, 'amt_paid' => 0, 'balance' => $gross - $discount, 'paid' => 0]);
    }

    public function test_the_same_payment_sent_twice_is_recorded_once()
    {
        $pr = $this->unpaid();
        $pay = function ($amount) use ($pr) { return $this->as('accountant')->postJson(route('payments.pay_now', Qs::hash($pr->id)), ['amt_paid' => $amount, 'method' => 'Cash']); };
        $pay('100')->assertOk();
        $pay('100')->assertStatus(422);
        $pay('50')->assertOk();
        $this->assertEquals(150, $pr->fresh()->amt_paid);
        $this->assertEquals(150, DB::table('receipts')->where('pr_id', $pr->id)->sum('amt_paid'));
        Carbon::setTestNow(now()->addMinute());
        $pay('100')->assertOk();   // a second payment of the same amount later is a real one
        $this->assertEquals(1050, $pr->fresh()->balance);
    }

    public function test_a_restored_bill_comes_back_as_it_was()
    {
        foreach ([[400, true, null], [0, false, 900.0], [250, true, 900.0]] as [$discount, $fixed, $amount]) {
            $pr = $this->unpaid($discount, $fixed, $amount);
            $was = $pr->balance;
            $this->as('accountant')->deleteJson(route('payments.cancel_bill', ['school', Qs::hash($pr->id)]), ['reason' => 'Billed in error'])->assertJson(['ok' => true]);
            $this->assertNull(PaymentRecord::find($pr->id));
            $this->as('super_admin')->postJson(route('finance.audit.restore', DB::table('finance_logs')->where('action', 'cancel_bill')->max('id')))->assertJson(['ok' => true]);
            $back = PaymentRecord::where(['student_id' => $this->sr->user_id, 'payment_id' => $this->t1->id])->first();
            $this->assertEquals([$was, $discount, $fixed, $amount], [$back->balance, $back->discount, $back->discount_fixed, $back->amount]);
            Fees::billSchoolFees($this->sr->fresh(), $this->t1->year);
            $this->assertEquals($was, $back->fresh()->balance);
            $back->delete();
        }
    }

    public function test_a_type_set_for_next_term_then_another_for_this_term_gives_the_full_discount()
    {
        $pr = $this->unpaid();
        $this->sr->update(['fee_discount_id' => $this->third->id]);
        Fees::changeDiscountNextTerm($this->sr->fresh());
        $all = FeeDiscount::create(['name' => 'Fourth child safety', 'kind' => 'percent', 'percent' => 100, 'next_term_only' => false, 'active' => true]);
        $this->sr->update(['fee_discount_id' => $all->id]);
        Fees::changeDiscount($this->sr->fresh(), $this->third->id);
        $this->assertEquals(1000, $pr->fresh()->discount);
        Fees::changeDiscount($this->sr->fresh(), $all->id);
        $this->assertEquals(1000, $pr->fresh()->discount);
    }

    public function test_income_and_expense_entries_can_be_changed_and_deleted_with_an_audit_line()
    {
        $t = \App\Models\FinanceTransaction::create(['type' => 'expense', 'category' => 'Fuel', 'amount' => 50, 'date' => now()->toDateString(), 'recorded_by' => User::where('user_type', 'super_admin')->value('id')]);
        $logs = function ($action) use ($t) { return DB::table('finance_logs')->where(['action' => $action, 'subject' => 'finance_transaction', 'subject_id' => $t->id])->count(); };
        $this->as('super_admin')->putJson(route('finance.transactions.update', Qs::hash($t->id)), ['type' => 'expense', 'category' => 'Fuel', 'amount' => '60', 'date' => now()->toDateString()])->assertOk();
        $this->assertEquals([60, 1], [$t->fresh()->amount, $logs('update_entry')]);
        $this->as('super_admin')->delete(route('finance.transactions.destroy', Qs::hash($t->id)))->assertRedirect();
        $this->assertEquals([null, 1], [$t->fresh(), $logs('delete_entry')]);
    }

    public function test_the_director_is_not_alerted_again_after_the_last_alert()
    {
        $year = $this->t1->year;
        $start = substr($year, 0, 4);
        DB::table('school_terms')->insert(['year' => $year, 'term' => 1, 'starts_on' => "$start-09-07", 'ends_on' => "$start-12-16"]);
        foreach (['next_bills_alerted' => $year.':1:due', 'next_bills_approved' => null, 'next_bills_sent' => null] as $type => $v) DB::table('settings')->updateOrInsert(['type' => $type], ['description' => $v]);
        $n = DB::table('notification_logs')->count();
        foreach (["$start-12-14 08:00", "$start-12-16 08:00"] as $at) {
            Carbon::setTestNow($at);
            \App\Support\SchoolCalendar::forget();
            $this->assertSame('Waiting for approval.', \App\Support\NextBills::run());
        }
        $this->assertSame($n, DB::table('notification_logs')->count());
    }

    public function test_next_terms_bills_on_hold_are_not_shown_approved_or_sent()
    {
        $year = $this->t1->year;
        $start = substr($year, 0, 4);
        DB::table('school_terms')->insert(['year' => $year, 'term' => 1, 'starts_on' => "$start-09-07", 'ends_on' => "$start-12-16"]);
        $set = function ($type, $v) { DB::table('settings')->updateOrInsert(['type' => $type], ['description' => $v]); };
        foreach (['next_bills_alerted', 'next_bills_approved', 'next_bills_sent', 'next_bills_hold'] as $type) $set($type, null);
        \App\Support\SchoolCalendar::forget();
        $this->assertNotNull(\App\Support\NextBills::waiting());

        $set('next_bills_hold', $year.':1');
        $this->assertNull(\App\Support\NextBills::waiting());
        $this->as('super_admin')->postJson(route('payments.next_bills'), ['approve' => '1']);
        $this->assertNull(DB::table('settings')->where('type', 'next_bills_approved')->value('description'));
        $n = DB::table('notification_logs')->count();
        $set('next_bills_approved', $year.':1');   // even if it had been approved before
        Carbon::setTestNow("$start-12-16 08:00");
        $this->assertSame('On hold.', \App\Support\NextBills::run());
        $this->assertSame($n, DB::table('notification_logs')->count());
        $this->as('super_admin')->get(route('payments.show', $year).'?term=2')->assertOk();
    }

    public function test_a_stopped_service_chosen_again_runs_again()
    {
        $this->as('accountant');
        $o = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Safety lunch', 'amount' => 80, 'active' => true, 'sort' => 1]);
        $year = $this->t1->year;
        $q = function () use ($o) { return \App\Models\OptionalFeeCharge::where(['student_id' => $this->sr->user_id, 'fee_option_id' => $o->id])->get(); };
        Fees::syncOptional($this->sr->user_id, $year, ['feeding' => [$o->id]]);
        Fees::syncOptional($this->sr->user_id, $year, []);
        $this->assertTrue((bool) $q()[0]->stopped);
        Fees::syncOptional($this->sr->user_id, $year, ['feeding' => [$o->id]]);
        $this->assertCount(1, $q());
        $this->assertFalse((bool) $q()[0]->stopped);
    }

    public function test_a_fee_with_payments_and_a_parent_with_children_cannot_be_deleted()
    {
        $pr = $this->bill(0, false);
        DB::table('receipts')->insert(['pr_id' => $pr->id, 'amt_paid' => 1300, 'balance' => 0, 'year' => $pr->year, 'created_at' => now(), 'updated_at' => now()]);
        $this->as('super_admin')->delete(route('payments.destroy', $this->t1->id));
        $this->assertNotNull(Payment::find($this->t1->id));
        $this->assertNotNull(PaymentRecord::find($pr->id));

        $parent = User::where('user_type', 'teacher')->first()->replicate();
        $parent->fill(['name' => 'Safety Parent', 'email' => 'safety-parent@example.test', 'username' => 'safety-parent', 'user_type' => 'parent']);
        $parent->code = 'SAFEPARENT';
        $parent->save();
        $this->sr->update(['my_parent_id' => $parent->id]);
        $this->as('super_admin')->delete(route('users.destroy', Qs::hash($parent->id)));
        $this->assertNotNull(User::find($parent->id));
    }

    public function test_saving_marks_never_blanks_a_pupil_left_out_or_a_row_with_a_mark_not_allowed()
    {
        $exam = DB::table('exams')->where(['term' => 1, 'year' => $this->t1->year])->value('id') ?: DB::table('exams')->insertGetId(['name' => 'Safety exam', 'term' => 1, 'year' => $this->t1->year]);
        $subject = DB::table('subjects')->insertGetId(['name' => 'Safety subject', 'slug' => 'SAF', 'my_class_id' => $this->sr->my_class_id, 'teacher_id' => User::where('user_type', 'teacher')->value('id')]);
        $key = \App\Support\Assessment::scheme()['exam'];
        $id = DB::table('marks')->insertGetId(['student_id' => $this->sr->user_id, 'subject_id' => $subject, 'my_class_id' => $this->sr->my_class_id, 'section_id' => $this->sr->section_id,
            'exam_id' => $exam, 'year' => $this->t1->year, 'exm' => 40, 'tex1' => 40]);
        $url = route('marks.update', [$exam, $this->sr->my_class_id, $this->sr->section_id, $subject]);
        $this->as('super_admin')->putJson($url, ['other' => 1]);
        $this->assertEquals(40, DB::table('marks')->where('id', $id)->value('tex1'));
        $this->as('super_admin')->putJson($url, [$key.'_'.$id => 5000])->assertJson(['ok' => false]);
        $this->assertEquals(40, DB::table('marks')->where('id', $id)->value('tex1'));
    }

    public function test_a_staff_childs_discount_leaves_only_pta_every_term_and_itemises_the_bill()
    {
        foreach (Payment::where('my_class_id', $this->sr->my_class_id)->get() as $p) {
            $p->items()->create(['name' => $p->term === 1 ? 'P.T,A' : 'P.T.A Dues', 'amount' => 50, 'sort' => 2]);
            $p->update(['amount' => $p->amount + 50]);
        }
        $this->t1->refresh();
        $this->as('super_admin')->postJson(route('finance.discounts.store'), ['name' => 'Staff safety', 'kind' => 'percent', 'staff' => 1, 'rates' => json_encode(self::STAFF)])->assertOk();
        $staff = FeeDiscount::where('name', 'Staff safety')->first();
        $this->assertSame('100%', $staff->label());
        $this->assertNull(Fees::termInvoice($this->sr->user_id)['itemised']);
        $bill = $this->unpaid();   // 1,350 now

        // For next term: this term's bill keeps its amount, next term's is down to the P.T.A dues.
        $this->sr->update(['fee_discount_id' => $staff->id]);
        Fees::changeDiscountNextTerm($this->sr->fresh());
        $this->assertEquals(0, $bill->fresh()->discount);
        $next = Fees::nextTermBill($this->sr->fresh());
        $this->assertSame('Staff safety', $next['itemised']);
        $this->assertEquals(50, $next['current']['balance']);
        $this->assertEquals([[1200, 1200, 0], [300, 300, 0], [50, 0, 50], [1550, 1500, 50]], array_map(function ($r) { return [$r['gross'], $r['discount'], $r['balance']]; }, array_slice($next['table'], 0, 4)));

        // For this term too, and a discount of the same size already entered by hand is not taken off twice.
        $bill->update(['discount_fixed' => false]);
        $this->sr->update(['next_discount_id' => FeeDiscount::create(['name' => 'Early safety', 'kind' => 'percent', 'percent' => 5, 'next_term_only' => true, 'active' => true])->id]);
        Fees::changeDiscount($this->sr->fresh(), null);
        $this->assertEquals([1300, 50], [$bill->fresh()->discount, $bill->fresh()->balance]);
        $bill->update(['discount_fixed' => true]);
        Fees::changeDiscount($this->sr->fresh(), null);
        $this->assertEquals(50, $bill->fresh()->balance);
        Fees::applyPayment($this->sr->user_id, 50, 'Cash');
        $now = Fees::termInvoice($this->sr->user_id);
        $this->assertEquals(0, $now['total']);
        $this->assertEquals([50, 50, 0], [$now['table'][2]['gross'], $now['table'][2]['paid'], $now['table'][2]['balance']]);

        // Later terms are billed the same way on their first day, until the type is changed.
        $t2 = Payment::where('my_class_id', $this->sr->my_class_id)->where('term', 2)->first();
        Carbon::setTestNow((substr($t2->year, 0, 4) + 1).'-01-20 09:00:00');
        Fees::billSchoolFees($this->sr->fresh(), $t2->year);
        $two = PaymentRecord::where(['student_id' => $this->sr->user_id, 'payment_id' => $t2->id])->first();
        $this->assertEquals([1500, 50], [$two->discount, $two->balance]);
        $this->assertEquals(50, Fees::termInvoice($this->sr->user_id)['total']);

        // The email and its PDF show the same table.
        $invoice = Fees::termInvoice($this->sr->user_id);
        foreach (['emails.term_invoice', 'pdf.bill'] as $view) {
            foreach ([$invoice, $next] as $i) {
                $html = view($view, ['school' => 'S', 'student' => 'P', 'parentName' => '', 'url' => '#', 'address' => '', 'email' => '', 'phone' => '', 'instructions' => '', 'invoice' => $i, 'word' => 'Bill'])->render();
                $this->assertStringContainsString('To pay', $html);
                $this->assertStringContainsString('-1,500.00', $html);
            }
        }
        $this->sr->update(['fee_discount_id' => null]);
        Fees::changeDiscount($this->sr->fresh(), $staff->id);
        $this->assertEquals(1550, $two->fresh()->balance);
        $this->assertNull(Fees::termInvoice($this->sr->user_id)['itemised']);
    }

    public function test_a_later_bill_discounted_by_hand_follows_the_staff_discount_when_it_is_chosen()
    {
        $t2 = Payment::where('my_class_id', $this->sr->my_class_id)->where('term', 2)->first();
        $t2->items()->create(['name' => 'P.T.A', 'amount' => 50, 'sort' => 2]);
        $t2->update(['amount' => 1550]);
        $pr = PaymentRecord::create(['student_id' => $this->sr->user_id, 'payment_id' => $t2->id, 'year' => $t2->year, 'amount' => 1550, 'discount' => 1550, 'discount_fixed' => true, 'amt_paid' => 0, 'balance' => 0, 'paid' => 1]);
        $staff = FeeDiscount::create(['name' => 'Staff safety', 'kind' => 'percent', 'percent' => 100, 'rates' => self::STAFF, 'staff' => true, 'active' => true]);
        $this->sr->update(['fee_discount_id' => $staff->id]);
        Fees::changeDiscountNextTerm($this->sr->fresh());
        $this->assertEquals([1500, 50, 0], [$pr->fresh()->discount, $pr->fresh()->balance, $pr->fresh()->paid]);
    }

    public function test_ticking_staff_child_brings_the_staff_discount_and_unticking_takes_it_off()
    {
        $staff = FeeDiscount::where('staff', true)->where('active', true)->orderBy('id')->first()
            ?: FeeDiscount::create(['name' => 'Staff safety', 'kind' => 'percent', 'percent' => 100, 'rates' => self::STAFF, 'staff' => true, 'active' => true]);
        $save = function ($tick, $discount) {
            $this->as('super_admin')->postJson(route('finance.assign.save'), ['student' => Qs::hash($this->sr->user_id), 'term' => 'next', 'services' => '{}', 'discount' => $discount, 'staff_child' => $tick])->assertOk();
            $sr = $this->sr->fresh();

            return [(int) $sr->fee_discount_id, (bool) $sr->staff_child];
        };
        $this->assertSame([$staff->id, true], $save(1, ''));
        $this->assertSame([0, false], $save(0, $staff->id));
        $this->assertSame([$staff->id, true], $save(0, $staff->id));   // the discount chosen on its own ticks it
        $this->assertSame([$this->third->id, false], $save(0, $this->third->id));
    }

    private function early(string $by, float $percent = 5, int $term = 1): void
    {
        $this->as('super_admin')->postJson(route('finance.early_payment'), ['term' => $this->t1->year.':'.$term, 'percent' => $percent, 'pay_by' => $by])->assertOk();
    }

    private function pay(PaymentRecord $pr, $amount, ?string $on = null)
    {
        Carbon::setTestNow(now()->addMinute());

        return $this->as('accountant')->postJson(route('payments.pay_now', Qs::hash($pr->id)), ['amt_paid' => $amount, 'method' => 'Cash', 'paid_on' => $on]);
    }

    public function test_each_item_service_and_shop_sale_has_its_own_discount()
    {
        $url = route('finance.discounts.store');
        $this->as('super_admin')->postJson($url, ['name' => 'Empty safety', 'kind' => 'percent', 'rates' => '{}'])->assertStatus(422);
        $this->as('super_admin')->postJson($url, ['name' => 'Big safety', 'kind' => 'percent', 'rates' => '{"tuition":150}'])->assertStatus(422);
        $this->as('super_admin')->postJson($url, ['name' => 'Mixed safety', 'kind' => 'percent', 'rates' => '{"tuition":"10","medical":"50","feeding":"20","books":"25","bus":""}'])->assertOk();
        $d = FeeDiscount::where('name', 'Mixed safety')->first();
        $this->assertEquals(['tuition' => 10, 'medical' => 50, 'feeding' => 20, 'books' => 25], $d->rateList());
        $this->assertSame(['50%', '25%', '20%', '10%'], array_column($d->summary(), 'rate'));

        $bill = $this->unpaid();
        $this->sr->update(['fee_discount_id' => $d->id]);
        Fees::changeDiscount($this->sr->fresh(), null);
        $this->assertEquals([250, 1050], [$bill->fresh()->discount, $bill->fresh()->balance]);   // 100 tuition + 150 medical

        $year = $this->t1->year;
        $lunch = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Safety lunch', 'amount' => 800, 'active' => true]);
        Fees::syncOptional($this->sr->user_id, $year, ['feeding' => [$lunch->id]]);
        $charge = \App\Models\OptionalFeeCharge::where(['student_id' => $this->sr->user_id, 'fee_option_id' => $lunch->id])->first();
        $this->assertEquals([640, 160], [$charge->amount, $charge->discount]);
        foreach (['Books & stationery' => [75, 25], 'Other' => [100, 0]] as $category => $want) {
            $item = \App\Models\InventoryItem::create(['name' => "Safety $category", 'category' => $category, 'price' => 100, 'stock' => 5, 'active' => true]);
            $sale = Fees::sell($this->sr->user_id, $year, $item, 1);
            $this->assertEquals($want, [$sale->amount, $sale->discount]);
        }
    }

    public function test_a_lunch_already_priced_for_staff_children_is_not_halved_again()
    {
        $staff = FeeDiscount::create(['name' => 'Staff safety', 'kind' => 'percent', 'percent' => 100, 'rates' => self::STAFF, 'staff' => true, 'active' => true]);
        $this->assertEquals([0, 400], [$staff->offService('feeding', 'DISCOUNTED STAFF CHILDREN LUNCH', 880), $staff->offService('feeding', 'Lunch', 800)]);
        $lunch = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Safety lunch', 'amount' => 800, 'active' => true]);
        $this->sr->update(['fee_discount_id' => $staff->id]);
        Fees::syncOptional($this->sr->user_id, $this->t1->year, ['feeding' => [$lunch->id]]);
        $row = collect(Fees::termInvoice($this->sr->user_id)['table'])->first(function ($r) { return ($r['gross'] ?? 0) == 800; });
        $this->assertEquals([400, 400], [$row['discount'], $row['balance']]);
    }

    public function test_fees_paid_in_full_by_the_date_get_the_early_payment_discount()
    {
        $by = now()->addDays(10)->toDateString();
        $pr = $this->unpaid();
        $this->early($by);
        $e = Fees::termInvoice($this->sr->user_id)['early'];
        $this->assertEquals([50, 1250, 1300], [$e['off'], $e['total'], $e['after']]);
        $this->assertEquals(1250, Fees::statement($this->sr->user_id)['school']['records'][0]['early']['amount']);

        $this->pay($pr, 1000)->assertOk();
        $this->assertEquals([0, 300], [$pr->fresh()->early_discount, $pr->fresh()->balance]);
        $this->pay($pr, 251)->assertStatus(422);   // more than the reduced amount
        $this->assertEquals(0, $pr->fresh()->early_discount);
        $this->pay($pr, 250)->assertOk();
        $pr->refresh();
        $this->assertEquals([50, 50, 0, 1], [$pr->early_discount, $pr->discount, $pr->balance, $pr->paid]);
        $this->assertNull(Fees::termInvoice($this->sr->user_id)['early']);

        // A nightly recalculation keeps it; reversing the payments puts the full price back.
        Fees::applyDiscount($this->sr->fresh(), $pr->year);
        $this->assertEquals([50, 0], [$pr->fresh()->discount, $pr->fresh()->balance]);
        \App\Support\FinanceLog::voidSchoolBill($pr->fresh(), 'Entered in error');
        $this->assertEquals([0, 0, 1300], [$pr->fresh()->early_discount, $pr->fresh()->discount, $pr->fresh()->balance]);
    }

    public function test_a_late_payment_is_at_the_full_price_unless_the_money_came_in_time()
    {
        Carbon::setTestNow(substr($this->t1->year, 0, 4).'-12-01 09:00:00');
        $by = now()->addDays(2)->toDateString();
        $this->early($by);
        $pr = $this->unpaid();
        Carbon::setTestNow(now()->addDays(5));
        $this->assertNull(Fees::termInvoice($this->sr->user_id)['early']);
        $this->pay($pr, 1250)->assertOk();
        $this->assertEquals([0, 50], [$pr->fresh()->early_discount, $pr->fresh()->balance]);

        // Recorded late, paid on the last day.
        DB::table('receipts')->where('pr_id', $pr->id)->delete();
        $pr->refresh()->update(['amt_paid' => 0, 'balance' => 1300, 'paid' => 0]);
        $this->pay($pr, 1250, $by)->assertOk();
        $this->assertEquals([50, 0], [$pr->fresh()->early_discount, $pr->fresh()->balance]);
    }

    public function test_early_payment_is_on_the_tuition_left_after_the_childs_own_discount()
    {
        $this->early(now()->addDays(10)->toDateString());
        $pr = $this->unpaid();
        $this->sr->update(['fee_discount_id' => $this->third->id]);
        Fees::changeDiscount($this->sr->fresh(), null);
        $e = Fees::termInvoice($this->sr->user_id)['early'];
        $this->assertEquals([25, 775], [$e['off'], $e['total']]);   // 1,300 less 500, then 5% of the other 500
        $this->pay($pr, 775)->assertOk();
        $this->assertEquals([525, 25, 0], [$pr->fresh()->discount, $pr->fresh()->early_discount, $pr->fresh()->balance]);
    }

    public function test_next_terms_fees_can_be_paid_early_online_only_once_next_terms_bills_are_out()
    {
        $this->early(now()->addDays(20)->toDateString(), 5, 2);
        $sr = $this->sr->fresh();
        $next = Fees::nextTermBill($sr);
        $this->assertEquals([60, 1440, 1440, false], [$next['early']['off'], $next['early']['total'], $next['payable'], $next['billed']]);

        $t2 = Payment::where('my_class_id', $sr->my_class_id)->where('term', 2)->first();
        $this->assertSame(1, Fees::billNextTerm($sr));
        $this->assertSame(0, Fees::billNextTerm($sr));
        $pr = PaymentRecord::where(['student_id' => $sr->user_id, 'payment_id' => $t2->id])->first();
        $this->assertTrue(Fees::nextTermBill($sr)['billed']);
        Fees::applyPayment($sr->user_id, 1440, 'Mobile payment');
        $this->assertEquals([60, 1440, 0], [$pr->fresh()->early_discount, $pr->fresh()->amt_paid, $pr->fresh()->balance]);
    }

    public function test_early_payment_can_be_turned_off()
    {
        $this->as('super_admin')->postJson(route('finance.early_payment'), ['term' => $this->t1->year.':1', 'percent' => 5, 'pay_by' => now()->subDay()->toDateString()])->assertStatus(422);
        $this->early(now()->addDays(10)->toDateString());
        $this->as('super_admin')->postJson(route('finance.early_payment'), ['remove' => 1])->assertOk();
        $this->unpaid();
        $this->assertNull(Fees::termInvoice($this->sr->user_id)['early']);
        $this->as('teacher')->postJson(route('finance.early_payment'), ['remove' => 1])->assertStatus(302);
    }

    public function test_every_bill_lists_each_item_and_what_is_still_owed()
    {
        $pr = $this->unpaid();
        Fees::applyPayment($this->sr->user_id, 300, 'Cash');
        $now = Fees::termInvoice($this->sr->user_id);
        $this->assertEquals([['Tuition Fee', 1000], ['Medical', 300], ['School fees · Term 1', 1300]], array_map(function ($r) { return [$r['label'], $r['amount']]; }, array_slice($now['table'], 0, 3)));
        $this->assertNull($now['itemised']);

        $next = Fees::nextTermBill($this->sr->fresh());
        $rows = array_map(function ($r) { return [$r['label'], $r['balance'], !empty($r['forward'])]; }, $next['table']);
        $this->assertSame('Tuition Fee', $rows[0][0]);
        $this->assertEquals(1500, $rows[2][1]);
        $this->assertEquals(1000, $rows[3][1]);
        $this->assertTrue($rows[3][2]);
        $this->assertStringContainsString('Term 1 fees', $rows[3][0]);
        $this->assertEquals(2500, $next['total']);
        $html = view('pdf.bill', ['school' => 'S', 'student' => 'P', 'parentName' => '', 'url' => '#', 'address' => '', 'email' => '', 'phone' => '', 'instructions' => '', 'invoice' => $next, 'word' => 'Bill'])->render();
        $this->assertStringContainsString('BALANCE BROUGHT FORWARD', $html);
        $this->assertStringContainsString('Medical', $html);
    }

    public function test_a_report_held_for_fees_goes_out_once_the_fees_are_paid_and_reports_are_released()
    {
        $exam = DB::table('exams')->where(['term' => 1, 'year' => $this->t1->year])->value('id') ?: DB::table('exams')->insertGetId(['name' => 'Release exam', 'term' => 1, 'year' => $this->t1->year]);
        DB::table('exam_records')->insert(['exam_id' => $exam, 'student_id' => $this->sr->user_id, 'my_class_id' => $this->sr->my_class_id, 'section_id' => $this->sr->section_id, 'year' => $this->t1->year, 'ave' => 70]);
        $sent = [];
        $send = function ($sr) use (&$sent) { $sent[] = $sr->user_id; };
        $deliver = function () use ($send) { return \App\Support\ReportRelease::deliver($this->sr->user_id, $send); };
        $this->unpaid();
        DB::table('settings')->where('type', 'reports_released')->delete();

        $this->assertSame('not released', $deliver());
        \App\Support\ReportRelease::release($exam, $this->t1->year, $this->sr->my_class_id + 1000, 1);   // another class
        $this->assertSame('not released', $deliver());
        \App\Support\ReportRelease::release($exam, $this->t1->year, $this->sr->my_class_id, $this->sr->section_id);
        $this->assertSame('owing', $deliver());
        Fees::applyPayment($this->sr->user_id, 1300, 'Cash');
        $this->assertSame('sent', $deliver());
        $this->assertSame([$this->sr->user_id], $sent);

        \App\Models\NotificationLog::create(['student_id' => $this->sr->user_id, 'channel' => 'email', 'kind' => 'report', 'recipient' => 'p@example.test', 'status' => 'sent']);
        $this->assertSame('already', $deliver());
        $this->assertCount(1, $sent);
    }

    public function test_cancelling_an_exited_students_bill_waits_for_the_director()
    {
        SchoolConfig::set('features', ['exited_bill_cancel_director']);
        $pr = $this->unpaid();
        $this->sr->update(['status' => 'left', 'grad' => 1, 'left_on' => '2026-12-15']);

        $this->as('accountant')->deleteJson(route('payments.cancel_bill', ['school', Qs::hash($pr->id)]), ['reason' => 'Parent asked to leave'])->assertJson(['ok' => true, 'msg' => 'Sent to the director for approval.']);
        $this->assertNotNull(PaymentRecord::find($pr->id));
        $this->as('accountant')->deleteJson(route('payments.cancel_bill', ['school', Qs::hash($pr->id)]), ['reason' => 'Parent asked to leave'])->assertJson(['ok' => false]);
        $req = DB::table('finance_logs')->where('action', 'cancel_request')->max('id');
        $this->as('accountant')->postJson(route('finance.audit.decide', $req), ['approve' => '1'])->assertJson(['ok' => false]);

        $this->as('super_admin')->postJson(route('finance.audit.decide', $req), ['approve' => '1'])->assertJson(['ok' => true]);
        $this->assertNull(PaymentRecord::find($pr->id));
        $this->as('super_admin')->postJson(route('finance.audit.decide', $req), ['approve' => '1'])->assertJson(['ok' => false]);

        // The director cancels straight away; a student still in school is not held up.
        $pr2 = $this->unpaid();
        $this->as('super_admin')->deleteJson(route('payments.cancel_bill', ['school', Qs::hash($pr2->id)]), ['reason' => 'Parent asked to leave'])->assertJson(['ok' => true]);
        $this->assertNull(PaymentRecord::find($pr2->id));
    }

    public function test_the_accountant_exits_students_only_with_the_switch()
    {
        $hash = Qs::hash($this->sr->id);
        $this->as('accountant')->post(route('students.leave', $hash), ['left_on' => '2026-12-15'])->assertRedirect();
        $this->assertSame(0, (int) $this->sr->fresh()->grad);
        SchoolConfig::set('features', ['accountant_exits_students']);
        $this->as('accountant')->postJson(route('students.leave', $hash), ['left_on' => '2026-12-15'])->assertJson(['ok' => true]);
        $this->assertSame('left', $this->sr->fresh()->status);
    }

    public function test_writing_off_a_partly_paid_bill_keeps_the_payments()
    {
        $pr = $this->unpaid();
        $gross = $pr->billAmount();
        Fees::applyPayment($this->sr->user_id, 500, 'Cash');
        $pr->refresh();
        $owed = Money::r($gross - $pr->discount - 500);
        $this->assertSame(500.0, Money::r($pr->amt_paid));

        $this->as('accountant')->postJson(route('payments.write_off', ['school', Qs::hash($pr->id)]), ['reason' => 'Left the school'])->assertJson(['ok' => true]);
        $pr->refresh();
        $this->assertSame(0.0, Money::r($pr->balance));
        $this->assertSame(500.0, Money::r($pr->amt_paid));
        $this->assertSame(1, DB::table('receipts')->where('pr_id', $pr->id)->count());
        $log = DB::table('finance_logs')->where('action', 'write_off')->orderByDesc('id')->first();
        $this->assertSame($owed, Money::r($log->amount));

        // Put back from the audit trail.
        $this->as('super_admin')->postJson(route('finance.audit.restore', $log->id))->assertJson(['ok' => true]);
        $this->assertSame($owed, Money::r($pr->fresh()->balance));

        // A pupil who has exited: the accountant's write-off waits for the director.
        SchoolConfig::set('features', ['exited_bill_cancel_director']);
        $this->sr->update(['status' => 'left', 'grad' => 1, 'left_on' => '2026-12-15']);
        $this->as('accountant')->postJson(route('payments.write_off', ['school', Qs::hash($pr->id)]), ['reason' => 'Left the school'])->assertJson(['msg' => 'Sent to the director for approval.']);
        $this->assertSame($owed, Money::r($pr->fresh()->balance));
        $req = DB::table('finance_logs')->where('action', 'cancel_request')->max('id');
        $this->as('super_admin')->postJson(route('finance.audit.decide', $req), ['approve' => '1'])->assertJson(['ok' => true]);
        $this->assertSame(0.0, Money::r($pr->fresh()->balance));
        $this->assertNotNull(PaymentRecord::find($pr->id));
    }

    public function test_paying_next_terms_whole_bill_early_covers_school_fees_and_services()
    {
        $year = $this->t1->year;
        $start = substr($year, 0, 4);
        DB::table('school_terms')->updateOrInsert(['year' => $year, 'term' => 1], ['starts_on' => "$start-09-07", 'ends_on' => "$start-12-16"]);
        \App\Support\SchoolCalendar::forget();
        DB::table('settings')->where('type', 'next_bills_hold')->delete();
        DB::table('settings')->updateOrInsert(['type' => 'next_bills_approved'], ['description' => $year.':1']);
        $lunch = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Early lunch', 'amount' => 300, 'active' => true]);
        $this->sr->update(['next_services' => json_encode(['for' => $year.':2', 'services' => ['feeding' => [$lunch->id], 'extracurricular' => [], 'bus_route_id' => '', 'bus_direction' => '']])]);
        $sr = $this->sr->fresh();

        $bill = Fees::nextTermBill($sr);
        $this->assertTrue(\App\Support\NextBills::released());
        $applied = Fees::applyPayment($sr->user_id, $bill['payable'], 'Mobile payment');
        $this->assertEquals(Money::r($bill['payable']), Money::r(collect($applied)->sum('amount')));
        $charge = \App\Models\OptionalFeeCharge::where(['student_id' => $sr->user_id, 'year' => $year, 'term' => 2, 'fee_option_id' => $lunch->id])->first();
        $this->assertNotNull($charge);
        $this->assertSame(0.0, $charge->balance);
        $this->assertSame(0.0, Money::r(Fees::nextTermBill($sr->fresh())['payable']));
    }

    public function test_a_term_opened_early_is_the_current_term_for_fees_but_reports_look_at_their_own_term()
    {
        $year = $this->t1->year;
        $start = (int) substr($year, 0, 4);
        DB::table('school_terms')->updateOrInsert(['year' => $year, 'term' => 2], ['starts_on' => ($start + 1).'-01-12', 'ends_on' => ($start + 1).'-03-24']);
        Carbon::setTestNow("$start-12-16 10:00");
        \App\Support\SchoolCalendar::forget();
        $this->assertSame(1, Fees::termNow($year));
        DB::table('settings')->updateOrInsert(['type' => 'open_term_early'], ['description' => json_encode([$year.':2' => "$start-12-16"])]);
        \App\Support\SchoolCalendar::forget();
        $this->assertSame(2, Fees::termNow($year));
        $this->assertSame([$start, 1], \App\Support\FinancePeriod::termOf(Carbon::parse("$start-12-15")));

        $sr = $this->sr->fresh();
        Fees::billDueTerms();
        $t2 = PaymentRecord::where('student_id', $sr->user_id)->where('year', $year)->whereHas('payment', function ($q) { $q->where('term', 2); })->first();
        $this->assertNotNull($t2);
        $exam = DB::table('exams')->where(['term' => 1, 'year' => $year])->value('id') ?: DB::table('exams')->insertGetId(['name' => 'Term one', 'term' => 1, 'year' => $year]);
        $this->assertGreaterThan(0, Fees::owedForReport($sr->user_id, $exam));   // Term 1 still owed: no report
        foreach (PaymentRecord::where('student_id', $sr->user_id)->get() as $pr) if ($pr->id !== $t2->id) $pr->update(['amt_paid' => $pr->billAmount() - $pr->discount, 'balance' => 0, 'paid' => 1]);
        $this->assertGreaterThan(0, Fees::termInvoice($sr->user_id)['total']);
        $this->assertSame(0.0, Fees::owedForReport($sr->user_id, $exam));

        // Paid in the early days: a Term 1 bill counts as Term 1 money, a Term 2 bill as Term 2 money.
        $t1pr = PaymentRecord::where('student_id', $sr->user_id)->where('id', '!=', $t2->id)->first();
        DB::table('receipts')->insert([['pr_id' => $t1pr->id, 'amt_paid' => 70, 'balance' => 0, 'year' => $year, 'paid_on' => "$start-12-16", 'method' => 'Cash'], ['pr_id' => $t2->id, 'amt_paid' => 30, 'balance' => 0, 'year' => $year, 'paid_on' => "$start-12-16", 'method' => 'Cash']]);
        $cash = function ($t) use ($year) { return \App\Support\Money::r(\App\Support\TermSelection::of([$year.':'.$t])->apply(DB::table('receipts'), 'paid_on')->where('paid_on', substr($year, 0, 4).'-12-16')->sum('amt_paid')); };
        $this->assertEquals([70.0, 30.0], [$cash(1), $cash(2)]);
        $this->assertEquals(100.0, \App\Support\Money::r(\App\Support\TermSelection::of([$year.':1', $year.':2'])->apply(DB::table('receipts as r'), 'r.paid_on')->where('r.paid_on', "$start-12-16")->sum('r.amt_paid')));

        // No fee reminders before the term itself starts, then they carry on as set.
        DB::table('settings')->updateOrInsert(['type' => 'fee_reminders'], ['description' => '7']);
        DB::table('settings')->updateOrInsert(['type' => 'fee_reminders_last'], ['description' => "$start-12-01"]);
        $n = DB::table('notification_logs')->where('kind', 'reminder')->count();
        $this->artisan('fees:remind')->assertExitCode(0);
        $this->assertSame($n, DB::table('notification_logs')->where('kind', 'reminder')->count());
        Carbon::setTestNow(($start + 1).'-01-12 09:00');
        \App\Support\SchoolCalendar::forget();
        $this->artisan('fees:remind')->assertExitCode(0);
        $this->assertSame(($start + 1).'-01-12', DB::table('settings')->where('type', 'fee_reminders_last')->value('description'));
    }

    public function test_choosing_a_class_never_bills_a_student_marked_not_billed()
    {
        $this->sr->update(['not_billed' => 1]);
        PaymentRecord::where('student_id', $this->sr->user_id)->delete();
        $this->as('accountant')->post(route('payments.select_class'), ['my_class_id' => $this->sr->my_class_id])->assertRedirect();
        $this->assertSame(0, PaymentRecord::where('student_id', $this->sr->user_id)->count());
        $this->sr->update(['not_billed' => 0]);
        $this->as('accountant')->post(route('payments.select_class'), ['my_class_id' => $this->sr->my_class_id])->assertRedirect();
        $this->assertGreaterThan(0, PaymentRecord::where('student_id', $this->sr->user_id)->count());
    }

    public function test_moving_class_does_not_bill_a_past_term_already_billed()
    {
        $year = $this->t1->year;
        $start = (int) substr($year, 0, 4);
        DB::table('school_terms')->updateOrInsert(['year' => $year, 'term' => 2], ['starts_on' => "$start-12-01", 'ends_on' => ($start + 1).'-03-24']);
        Carbon::setTestNow("$start-12-16 10:00");
        \App\Support\SchoolCalendar::forget();
        $this->assertSame(2, Fees::termNow($year));
        $other = \App\Models\MyClass::where('id', '!=', $this->sr->my_class_id)->first();
        Payment::create(['title' => 'Other class T1', 'amount' => 900, 'my_class_id' => $other->id, 'year' => $year, 'term' => 1, 'student_category' => 'all', 'ref_no' => 'OC1']);
        Payment::create(['title' => 'Other class T2', 'amount' => 950, 'my_class_id' => $other->id, 'year' => $year, 'term' => 2, 'student_category' => 'all', 'ref_no' => 'OC2']);
        Fees::billSchoolFees($this->sr->fresh(), $year);
        $t1Before = PaymentRecord::where('student_id', $this->sr->user_id)->whereHas('payment', function ($q) { $q->where('term', 1); })->count();
        $this->assertGreaterThan(0, $t1Before);
        $this->sr->update(['my_class_id' => $other->id]);
        $this->as('accountant')->post(route('payments.select_class'), ['my_class_id' => $other->id])->assertRedirect();
        $this->assertSame($t1Before, PaymentRecord::where('student_id', $this->sr->user_id)->whereHas('payment', function ($q) { $q->where('term', 1); })->count());
        $this->assertTrue(PaymentRecord::where('student_id', $this->sr->user_id)->whereHas('payment', function ($q) { $q->where('title', 'Other class T2'); })->exists());
    }

    public function test_a_report_card_link_opens_only_when_fees_are_paid_and_pennies_do_not_count()
    {
        $year = $this->t1->year;
        SchoolConfig::set('features', ['report_after_fees_cleared']);
        $exam = DB::table('exams')->where(['term' => 1, 'year' => $year])->value('id') ?: DB::table('exams')->insertGetId(['name' => 'Term one', 'term' => 1, 'year' => $year]);
        DB::table('exam_records')->insert(['exam_id' => $exam, 'student_id' => $this->sr->user_id, 'my_class_id' => $this->sr->my_class_id, 'section_id' => $this->sr->section_id, 'year' => $year]);
        Fees::billSchoolFees($this->sr->fresh(), $year);
        $url = \App\Support\Notices::reportUrl($this->sr->user_id, $exam);
        $this->assertGreaterThan(1, Fees::owedForReport($this->sr->user_id, $exam));
        $this->get($url)->assertOk()->assertSee('once the fees are paid');
        foreach (PaymentRecord::where('student_id', $this->sr->user_id)->get() as $pr) $pr->update(['amt_paid' => $pr->billAmount() - $pr->discount - 0.4, 'balance' => 0.4]);
        $this->assertSame(0.0, Fees::owedForReport($this->sr->user_id, $exam));
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(route('reports.link', ['student' => $this->sr->user_id, 'exam' => $exam]))->assertStatus(403);   // not signed
    }

    public function test_report_by_sms_goes_to_the_number_typed_only_when_fees_are_paid()
    {
        $year = $this->t1->year;
        config(['sms.driver' => 'log', 'sms.allowlist' => '']);
        SchoolConfig::set('features', ['report_after_fees_cleared']);
        $exam = DB::table('exams')->where(['term' => 1, 'year' => $year])->value('id') ?: DB::table('exams')->insertGetId(['name' => 'Term one', 'term' => 1, 'year' => $year]);
        DB::table('exam_records')->insert(['exam_id' => $exam, 'student_id' => $this->sr->user_id, 'my_class_id' => $this->sr->my_class_id, 'section_id' => $this->sr->section_id, 'year' => $year]);
        Fees::billSchoolFees($this->sr->fresh(), $year);
        $url = route('marks.sms_report', [Qs::hash($this->sr->user_id), $exam, $year]);

        $this->as('super_admin')->postJson($url, ['phones' => '0531112222'])->assertJson(['ok' => false]);   // owes
        foreach (PaymentRecord::where('student_id', $this->sr->user_id)->get() as $pr) $pr->update(['amt_paid' => $pr->billAmount() - $pr->discount, 'balance' => 0]);
        $this->as('super_admin')->postJson($url, ['phones' => ''])->assertJson(['ok' => false]);
        // Paid: it goes to the number typed, once (no SMS provider in tests, so it is logged as not delivered).
        $this->as('super_admin')->postJson($url, ['phones' => '0531112222, 0531112222'])->assertJsonFragment(['msg' => 'SMS not sent: SMS provider not configured (SMS_DRIVER=log). Message written to the log only.']);
        $this->assertSame(1, DB::table('notification_logs')->where(['student_id' => $this->sr->user_id, 'kind' => 'report', 'channel' => 'sms', 'recipient' => '233531112222'])->count());
    }

    public function test_a_term_not_started_shows_no_balance_brought_forward()
    {
        Fees::billSchoolFees($this->sr->fresh(), $this->t1->year);
        $id = (int) $this->sr->user_id;
        $this->assertEquals(1300, Fees::termInvoice($id)['total']);
        $this->assertNull(Fees::invoiceOf($id, 2));   // Term 2 has not started
        // Once it has started, what Term 1 left unpaid is brought forward.
        Carbon::setTestNow((substr($this->t1->year, 0, 4) + 1).'-01-20 09:00:00');
        \App\Support\SchoolCalendar::forget();
        $two = Fees::invoiceOf($id, 2);
        $this->assertEquals(1300, $two['forward']['total']);
        $this->assertEquals(1300, Fees::invoiceOf($id, 1)['total']);
    }

    public function test_a_one_time_discount_for_this_term_comes_off_the_bill_already_made_once()
    {
        $year = $this->t1->year;
        $five = FeeDiscount::create(['name' => 'Early safety', 'kind' => 'percent', 'percent' => 5, 'next_term_only' => true, 'active' => true]);
        Fees::billSchoolFees($this->sr->fresh(), $year);
        $bill = PaymentRecord::where(['student_id' => $this->sr->user_id, 'payment_id' => $this->t1->id])->first();
        $save = function (string $term, $discount) {
            return $this->as('accountant')->postJson(route('finance.assign.save'), ['student' => Qs::hash($this->sr->user_id), 'term' => $term, 'discount' => $discount, 'services' => '{}', 'staff_child' => 0]);
        };
        $figures = function () use ($bill) { $b = $bill->fresh(); return [(float) $b->discount, (float) $b->balance]; };

        // Picked for next term by mistake: nothing off this term. Then for this term: 5% of 1,000 off, and not again next term.
        $save('next', $five->id)->assertJson(['ok' => true]);
        $this->assertEquals([0, 1300], $figures());
        $save('current', $five->id)->assertJson(['ok' => true, 'msg' => 'Saved. 50.00 taken off Term 1 school fees.']);
        $this->assertEquals([50, 1250], $figures());
        $this->assertNull($this->sr->fresh()->next_discount_id);
        $bill1 = Fees::termInvoice($this->sr->user_id);
        $this->assertEquals(['Early safety', 50, 1250], [$bill1['itemised'], $bill1['once'], $bill1['total']]);
        $save('current', $five->id)->assertJson(['ok' => true, 'msg' => 'Saved.']);
        $this->assertEquals([50, 1250], $figures());
        Fees::applyDiscount($this->sr->fresh(), $year);   // recalculated at night
        $this->assertEquals([50, 1250], $figures());

        // The automatic early payment discount is not added on top.
        \App\Support\EarlyPayment::save(['year' => $year, 'term' => 1, 'percent' => 5, 'pay_by' => now()->addDays(5)->toDateString()]);
        $this->assertNull(Fees::termInvoice($this->sr->user_id)['early']);
        \App\Support\EarlyPayment::save(null);

        // Cleared: back to the full price. A bill already paid is left alone.
        $save('current', '')->assertJson(['ok' => true]);
        $this->assertEquals([0, 1300], $figures());
        $bill->fresh()->update(['amt_paid' => 1300, 'balance' => 0, 'paid' => 1]);
        $save('current', $five->id)->assertJson(['ok' => false]);
        $this->assertEquals([0, 0], $figures());
    }

    public function test_a_parents_new_email_replaces_the_old_one_and_email_to_parent_sends_no_sms()
    {
        $p = User::where('user_type', 'parent')->first()->replicate();
        $p->fill(['name' => 'Contact Parent', 'email' => 'old-mother@example.test', 'username' => 'safety-parent', 'phone' => '0201112222']);
        $p->code = 'SAFEPARENT';
        $p->save();
        \App\Models\ParentDetail::create(['user_id' => $p->id, 'mother_email' => 'old-mother@example.test', 'mother_phone' => '0201112222', 'father_email' => 'father@example.test']);
        $this->sr->update(['my_parent_id' => $p->id]);
        $save = function (array $d) use ($p) {
            $this->as('super_admin')->putJson(route('users.update', Qs::hash($p->id)), $d + ['name' => 'Contact Parent', 'gender' => 'Female', 'address' => 'East Legon Hills', 'state_id' => 1, 'nal_id' => 1])->assertJson(['ok' => true]);
            return \App\Support\Notices::recipients($this->sr->fresh());
        };
        // Changed on the account: the old one is gone everywhere; the father's stays.
        $to = $save(['email' => 'new-mother@example.test', 'phone' => '0201112222', 'mother_email' => 'old-mother@example.test']);
        $this->assertSame(['new-mother@example.test', 'father@example.test'], $to['emails']);
        // Changed in the mother's details: the account follows. The father's can be corrected too.
        $to = $save(['email' => 'new-mother@example.test', 'phone' => '0201112222', 'mother_phone' => '0203334444', 'father_email' => 'dad@example.test']);
        $this->assertSame(['233203334444'], $to['phones']);
        $this->assertSame(['new-mother@example.test', 'dad@example.test'], $to['emails']);

        \Illuminate\Support\Facades\Mail::fake();
        config(['mail.driver' => 'smtp', 'mail.host' => 'smtp.example.test', 'mail.username' => 'u', 'sms.driver' => 'log', 'sms.allowlist' => '']);
        \App\Support\Notices::sendReport($this->sr->fresh(), 'Term 1', 'pdf', false);
        $log = DB::table('notification_logs')->where(['student_id' => $this->sr->user_id, 'kind' => 'report'])->get();
        $this->assertEquals([2, 0], [$log->where('channel', 'email')->where('status', 'sent')->count(), $log->where('channel', 'sms')->count()]);
    }
}
