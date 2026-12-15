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

/** A discount chosen for next term changes next term's bill only; chosen for this term it is never taken off twice. */
class NextTermDiscountTest extends TestCase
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
        $u->fill(['name' => 'Discount Pupil', 'email' => 'discount-pupil@example.test', 'username' => 'discount-pupil', 'user_type' => 'student']);
        $u->code = 'DISCPUPIL';
        $u->save();
        $row = (array) DB::table('student_records')->first();
        unset($row['id']);
        $id = DB::table('student_records')->insertGetId(array_merge($row, ['user_id' => $u->id, 'my_class_id' => $class, 'section_id' => $section, 'session' => $year, 'grad' => 0,
            'status' => 'active', 'adm_no' => 'DISC-1', 'fee_discount_id' => null, 'next_discount_id' => null, 'not_billed' => 0, 'staff_child' => 0]));
        $this->sr = \App\Models\StudentRecord::find($id);
        Payment::whereNull('my_class_id')->where('year', $year)->delete();
        foreach ([1 => 1000, 2 => 1200] as $term => $tuition) {
            $p = Payment::create(['title' => "Term $term fees", 'amount' => $tuition + 300, 'student_category' => 'all', 'my_class_id' => $class, 'year' => $year, 'term' => $term, 'ref_no' => "DISC$term"]);
            $p->items()->create(['name' => 'Tuition Fee', 'amount' => $tuition, 'sort' => 0]);
            $p->items()->create(['name' => 'Medical', 'amount' => 300, 'sort' => 1]);
            if ($term === 1) $this->t1 = $p;
        }
        $this->third = FeeDiscount::create(['name' => 'Third child test', 'kind' => 'percent', 'percent' => 50, 'next_term_only' => false, 'active' => true]);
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

    private function choose(string $term, $discount): void
    {
        $this->actingAs(User::where('user_type', 'accountant')->first())->post(route('finance.assign.save'), ['student' => Qs::hash($this->sr->user_id),
            'term' => $term, 'services' => '{}', 'discount' => $discount, 'staff_child' => 0])->assertJson(['ok' => true]);
    }

    private function nextSchoolFees(): float
    {
        return (float) collect(Fees::nextTermBill($this->sr->fresh())['table'])->first(function ($r) { return strpos($r['label'], 'School fees') === 0; })['balance'];
    }

    public function testNextTermLeavesAnImportedBillAlone()
    {
        $bill = $this->bill(500, true);
        $this->assertEquals(1500, $this->nextSchoolFees());
        $this->choose('next', $this->third->id);
        $this->assertEquals([500, 800], [$bill->fresh()->discount, $bill->fresh()->amt_paid]);
        $this->assertEquals(900, $this->nextSchoolFees());

        // Term 2 starts: its bill has the discount and Term 1 still has its own.
        Carbon::setTestNow(((int) substr($this->t1->year, 0, 4) + 1).'-01-05 09:00:00');
        Fees::billSchoolFees($this->sr->fresh(), $this->t1->year);
        $t2 = PaymentRecord::where('student_id', $this->sr->user_id)->where('payment_id', '!=', $this->t1->id)->first();
        $this->assertEquals([600, 900, 500], [$t2->discount, $t2->balance, $bill->fresh()->discount]);
    }

    public function testNextTermLeavesABillWithoutADiscountAloneEvenOvernight()
    {
        $bill = $this->bill(0, false);
        $this->choose('next', $this->third->id);
        Fees::billSchoolFees($this->sr->fresh(), $this->t1->year);
        $this->assertEquals(0, $bill->fresh()->discount);
        $this->assertEquals(900, $this->nextSchoolFees());

        $this->choose('next', '');
        $this->assertEquals([0, 1500], [$bill->fresh()->discount, $this->nextSchoolFees()]);
    }

    public function testThisTermNeverTakesTheDiscountOffTwice()
    {
        $bill = $this->bill(500, true);
        $this->choose('current', $this->third->id);
        $this->assertEquals(500, $bill->fresh()->discount);

        // Never more than the tuition.
        $full = FeeDiscount::create(['name' => 'Fourth child test', 'kind' => 'percent', 'percent' => 100, 'next_term_only' => false, 'active' => true]);
        $this->sr->update(['fee_discount_id' => null]);
        $this->choose('current', $full->id);
        $this->assertEquals(1000, $bill->fresh()->discount);
    }
}
