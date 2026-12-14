<?php

namespace Tests\Feature;

use App\Helpers\Qs;
use App\Models\FeeDiscount;
use App\Models\Payment;
use App\Models\PaymentRecord;
use App\Support\Fees;
use App\Support\SchoolConfig;
use App\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Payments, cancelled bills, services and marks: nothing is lost, doubled or blanked. */
class MoneySafetyTest extends TestCase
{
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
        $this->as('super_admin')->postJson(route('finance.discounts.store'), ['name' => 'Staff safety', 'kind' => 'percent', 'percent' => 100, 'except_pta' => 1])->assertOk();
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
        $staff = FeeDiscount::create(['name' => 'Staff safety', 'kind' => 'percent', 'percent' => 100, 'except_pta' => true, 'active' => true]);
        $this->sr->update(['fee_discount_id' => $staff->id]);
        Fees::changeDiscountNextTerm($this->sr->fresh());
        $this->assertEquals([1500, 50, 0], [$pr->fresh()->discount, $pr->fresh()->balance, $pr->fresh()->paid]);
    }

    public function test_ticking_staff_child_brings_the_staff_discount_and_unticking_takes_it_off()
    {
        $staff = FeeDiscount::where('except_pta', true)->where('active', true)->orderBy('id')->first()
            ?: FeeDiscount::create(['name' => 'Staff safety', 'kind' => 'percent', 'percent' => 100, 'except_pta' => true, 'active' => true]);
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
}
