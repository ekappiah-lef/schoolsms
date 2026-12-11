<?php

namespace Tests\Feature;

use App\Helpers\Qs;
use App\Models\Payment;
use App\Models\StudentRecord;
use App\Support\Fees;
use App\Support\FinanceSummary;
use App\Support\Lists;
use App\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Fee class until billed, bulk services from next term, one name per fee item, categories from the list only. */
class FeeSetupChangesTest extends TestCase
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

    public function testFeeClassCanChangeUntilBilled()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        $class = DB::table('my_classes')->first();
        $p = Payment::create(['title' => 'Next term fees', 'amount' => 100, 'year' => Qs::getCurrentSession(), 'my_class_id' => null, 'ref_no' => 'T'.mt_rand(), 'student_category' => 'all']);

        $this->actingAs($admin)->putJson(route('payments.update', $p->id), ['title' => 'Next term fees', 'my_class_id' => $class->id])->assertJson(['ok' => true]);
        $this->assertSame((int) $class->id, (int) $p->fresh()->my_class_id);

        $student = DB::table('student_records')->first();
        DB::table('payment_records')->insert(['payment_id' => $p->id, 'student_id' => $student->user_id, 'year' => $p->year, 'ref_no' => 'R'.mt_rand(), 'amt_paid' => 0, 'balance' => 100, 'paid' => 0]);
        $this->actingAs($admin)->putJson(route('payments.update', $p->id), ['title' => 'Next term fees', 'my_class_id' => ''])->assertJson(['ok' => false]);
        $this->assertSame((int) $class->id, (int) $p->fresh()->my_class_id);
    }

    public function testBulkServiceFromNextTerm()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        $option = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Lunch', 'amount' => 50, 'active' => true]);
        $students = StudentRecord::where('grad', 0)->limit(2)->get();
        // The school year of today's date (a fresh database is seeded with an old year).
        [$y] = \App\Support\FinancePeriod::termOf(now());
        DB::table('settings')->where('type', 'current_session')->update(['description' => $y.'-'.($y + 1)]);
        \Illuminate\Support\Facades\Cache::flush();
        $year = Qs::getCurrentSession();
        $this->assertSame($y.'-'.($y + 1), $year);
        $before = DB::table('optional_fee_charges')->count();

        $this->actingAs($admin)->postJson(route('finance.services.add', 'feeding'), [
            'students' => $students->map(function ($s) { return Qs::hash($s->user_id); })->implode(','), 'option' => $option->id, 'period' => implode(':', Fees::nextTerm($year, Fees::termNow($year))),
        ])->assertJson(['ok' => true]);
        // Only this term or next term.
        $this->actingAs($admin)->postJson(route('finance.services.add', 'feeding'), [
            'students' => Qs::hash($students[0]->user_id), 'option' => $option->id, 'period' => '1999-2000:1',
        ])->assertJson(['ok' => false]);
        // The roster opens on the Academic Period filter.
        $this->actingAs($admin)->get(route('finance.services', 'feeding').'?periods='.$year.':'.Fees::termNow($year))->assertOk()
            ->assertInertia(function ($p) { $p->has('selection.keys')->where('addTerm.next', false); });

        $this->assertSame($before, DB::table('optional_fee_charges')->count());   // nothing billed this term
        foreach ($students as $s) $this->assertContains($option->id, Fees::nextServices($s->fresh(), $year)['feeding']);
    }

    public function testItemSpellingsShareOneName()
    {
        foreach ([['Tuition', 'Tuition Fee'], ['MEDICALS', 'Medical fee'], ['P.T.A', 'P.T.A Dues'], ['Extra - Curricular fee', 'EXTRA-CURRICULAR'], ['Books & Stationery', 'Books and Stationery']] as [$a, $b]) {
            $this->assertSame(FinanceSummary::itemKey($a), FinanceSummary::itemKey($b));
        }
        $this->assertNotSame(FinanceSummary::itemKey('Admission Fee'), FinanceSummary::itemKey('Admission Form'));
    }

    public function testExpenseCategoryMustBeFromTheList()
    {
        $acc = User::where('user_type', 'super_admin')->first();
        Lists::set('expense_categories', ['Salaries']);
        $base = ['type' => 'expense', 'amount' => 10, 'date' => now()->toDateString(), 'method' => 'Cash'];

        $this->actingAs($acc)->postJson(route('finance.transactions.store'), $base + ['category' => 'Something new'])->assertStatus(422);
        $this->assertSame(['Salaries'], Lists::get('expense_categories'));
        $this->actingAs($acc)->postJson(route('finance.transactions.store'), $base + ['category' => 'Salaries'])->assertJson(['ok' => true]);
    }

    /** Fee breakdown adds up to the students' own bills: more or less than the fee's items, and fees without items. */
    public function testFeeBreakdownMatchesTheBills()
    {
        $year = Qs::getCurrentSession();
        $students = DB::table('student_records')->limit(3)->pluck('user_id')->all();
        $itemised = Payment::create(['title' => 'Recon fees', 'amount' => 300, 'year' => $year, 'term' => 3, 'ref_no' => 'T'.mt_rand(), 'student_category' => 'all']);
        $itemised->items()->create(['name' => 'Tuition', 'amount' => 200, 'sort' => 0]);
        $itemised->items()->create(['name' => 'P.T.A', 'amount' => 100, 'sort' => 1]);
        $plain = Payment::create(['title' => 'Recon books', 'amount' => 0, 'year' => $year, 'term' => 3, 'ref_no' => 'T'.mt_rand(), 'student_category' => 'all']);
        $bills = [
            [$itemised->id, $students[0], 450, 20, 300],    // more than the items
            [$itemised->id, $students[1], 250, 0, 250],     // less than the items
            [$plain->id, $students[2], 120, 10, 50],        // a fee without items, amount 0
        ];
        foreach ($bills as [$pid, $sid, $amount, $disc, $paid]) {
            DB::table('payment_records')->insert(['payment_id' => $pid, 'student_id' => $sid, 'year' => $year, 'ref_no' => 'R'.mt_rand(), 'amount' => $amount, 'discount' => $disc, 'amt_paid' => $paid, 'balance' => $amount - $disc - $paid, 'paid' => 0]);
        }

        $d = FinanceSummary::itemBreakdown(\App\Support\TermSelection::of([$year.':3']));
        $mine = collect($d['rows'])->filter(function ($r) { return str_starts_with($r['fee'], 'Recon '); });
        $this->assertEqualsWithDelta(450 - 20 + 250 + 120 - 10, $mine->sum('amount'), 0.001);
        $this->assertEqualsWithDelta(300 + 250 + 50, $mine->sum('paid'), 0.001);
        $this->assertContains(FinanceSummary::OTHER_CHARGES, $mine->pluck('item')->all());
        $this->assertContains('Recon books', $mine->pluck('item')->all());

        // The parent's statement lists items that add up to each bill.
        foreach (Fees::statement($students[1], $year)['school']['records'] as $b) {
            if ($b['title'] === 'Recon fees') $this->assertEqualsWithDelta($b['gross'], collect($b['items'])->sum('amount'), 0.001);
        }
    }

    /** A bill above the fee by exactly some New Admission items shows those items by name. */
    public function testAdmissionItemsOnABillAreNamed()
    {
        $year = Qs::getCurrentSession();
        $cls = DB::table('my_classes')->value('id');
        $sid = DB::table('student_records')->value('user_id');
        $fee = Payment::create(['title' => 'Named fees', 'amount' => 200, 'my_class_id' => $cls, 'year' => $year, 'term' => 3, 'ref_no' => 'T'.mt_rand(), 'student_category' => 'old']);
        $fee->items()->create(['name' => 'Tuition', 'amount' => 200, 'sort' => 0]);
        $new = Payment::create(['title' => 'Named new', 'amount' => 0, 'my_class_id' => $cls, 'year' => $year, 'term' => 3, 'ref_no' => 'T'.mt_rand(), 'student_category' => 'new']);
        foreach ([['Admission Fee', 500], ['Admission Form', 30], ['ID Card', 200], ['Tuition Fee', 200]] as $n => [$name, $amt]) $new->items()->create(['name' => $name, 'amount' => $amt, 'sort' => $n]);
        $id = DB::table('payment_records')->insertGetId(['payment_id' => $fee->id, 'student_id' => $sid, 'year' => $year, 'ref_no' => 'R'.mt_rand(), 'amount' => 430, 'discount' => 0, 'amt_paid' => 0, 'balance' => 430, 'paid' => 0]);

        [$items] = FinanceSummary::billItems(\App\Models\PaymentRecord::find($id));
        $this->assertSame(['Tuition', 'Admission Form', 'ID Card'], array_column($items, 0));
    }

    /** Add students follows Roles and permissions: an accountant with Services can add, a teacher cannot. */
    public function testAccountantCanAddStudentsToAService()
    {
        $option = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Lunch', 'amount' => 50, 'active' => true]);
        $sid = Qs::hash(StudentRecord::where('grad', 0)->value('user_id'));
        $year = Qs::getCurrentSession();
        $period = $year.':'.Fees::termNow($year);
        $acc = User::factory()->create(['user_type' => 'accountant']);
        $this->actingAs($acc)->postJson(route('finance.services.add', 'feeding'), ['students' => $sid, 'option' => $option->id, 'period' => $period])->assertJson(['ok' => true]);
        $teacher = User::factory()->create(['user_type' => 'teacher']);
        $this->actingAs($teacher)->postJson(route('finance.services.add', 'feeding'), ['students' => $sid, 'option' => $option->id, 'period' => $period]);
        $this->assertSame(0, DB::table('optional_fee_charges')->where('fee_option_id', $option->id)->count() - 1);
    }

    /** Next term's list shows who will be billed (carried over from this term), and bus pupils with no route. */
    public function testNextTermListShowsCarriedOverAndMissingRoutes()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        [$y] = \App\Support\FinancePeriod::termOf(now());
        DB::table('settings')->where('type', 'current_session')->update(['description' => $y.'-'.($y + 1)]);
        $year = Qs::getCurrentSession();
        $term = Fees::termNow($year);
        $next = implode(':', Fees::nextTerm($year, $term));
        if (!in_array($next, \App\Support\TermSelection::allKeys(), true)) $this->markTestSkipped('Next term is in next school year.');
        [$a, $b] = StudentRecord::where('grad', 0)->limit(2)->get()->all();
        DB::table('optional_fee_charges')->whereIn('student_id', [$a->user_id, $b->user_id])->delete();
        $a->update(['next_services' => null, 'status' => 'active']); $b->update(['next_services' => null, 'status' => 'active']);
        $option = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Lunch', 'amount' => 50, 'active' => true]);
        $this->actingAs($admin)->postJson(route('finance.services.add', 'feeding'), ['students' => Qs::hash($a->user_id), 'option' => $option->id, 'period' => $year.':'.$term])->assertJson(['ok' => true]);
        DB::table('optional_fee_charges')->insert(['student_id' => $b->user_id, 'group' => 'bus', 'label' => 'Bus · Somewhere', 'amount' => 100, 'amt_paid' => 0, 'year' => $year, 'term' => $term, 'created_at' => now(), 'updated_at' => now()]);

        $rows = function ($group) use ($admin, $next) {
            $p = null;
            $this->actingAs($admin)->get(route('finance.services', $group).'?periods='.$next)->assertOk()
                ->assertInertia(function ($page) use (&$p) { $p = $page->toArray()['props']['rows']; });
            return collect($p)->keyBy('id');
        };
        $feeding = $rows('feeding');
        $this->assertSame('next', $feeding[Qs::hash($a->user_id)]['pending']);
        $this->assertEqualsWithDelta(50, $feeding[Qs::hash($a->user_id)]['amount'], 0.001);
        $this->assertSame('route', $rows('bus')[Qs::hash($b->user_id)]['pending']);

        // The pupil's next-term bill lists the service by name, and the payment page shows it.
        [$ny, $nt] = explode(':', $next);
        Payment::create(['title' => 'Next fees', 'amount' => 300, 'my_class_id' => $a->my_class_id, 'year' => $ny, 'term' => $nt, 'ref_no' => 'T'.mt_rand(), 'student_category' => 'all']);
        $a->update(['not_billed' => 0]);
        $bill = Fees::nextTermBill($a->fresh());
        $this->assertNotNull($bill);
        $this->assertTrue(collect($bill['table'])->contains(function ($l) { return strpos($l['label'], 'Lunch · ') === 0 && abs($l['amount'] - 50) < 0.001; }));
        $this->actingAs($admin)->get(route('payments.invoice', Qs::hash($a->user_id)))->assertOk()
            ->assertInertia(function ($p) { $p->has('nextInvoice.table'); });
    }

    /** services_no_carry_over: next term is billed only for the services staff add for it. */
    public function testNoCarryOverBillsOnlyWhatStaffAdd()
    {
        $admin = User::where('user_type', 'super_admin')->first();
        [$y] = \App\Support\FinancePeriod::termOf(now());
        DB::table('settings')->where('type', 'current_session')->update(['description' => $y.'-'.($y + 1)]);
        $year = Qs::getCurrentSession();
        $term = Fees::termNow($year);
        $next = implode(':', Fees::nextTerm($year, $term));
        if (!in_array($next, \App\Support\TermSelection::allKeys(), true)) $this->markTestSkipped('Next term is in next school year.');
        [$a, $b] = StudentRecord::where('grad', 0)->limit(2)->get()->all();
        DB::table('optional_fee_charges')->whereIn('student_id', [$a->user_id, $b->user_id])->delete();
        $a->update(['next_services' => null, 'status' => 'active']); $b->update(['next_services' => null, 'status' => 'active']);
        $option = \App\Models\FeeOption::create(['group' => 'feeding', 'name' => 'Lunch', 'amount' => 50, 'active' => true]);
        // Both on Lunch this term.
        $this->actingAs($admin)->postJson(route('finance.services.add', 'feeding'), ['students' => Qs::hash($a->user_id).','.Qs::hash($b->user_id), 'option' => $option->id, 'period' => $year.':'.$term])->assertJson(['ok' => true]);

        \App\Support\SchoolConfig::set('features', ['services_no_carry_over']);
        $this->assertSame([], Fees::nextServices($a->fresh(), $year)['feeding']);
        // Staff add only $a for next term.
        $this->actingAs($admin)->postJson(route('finance.services.add', 'feeding'), ['students' => Qs::hash($a->user_id), 'option' => $option->id, 'period' => $next])->assertJson(['ok' => true]);
        $p = null;
        $this->actingAs($admin)->get(route('finance.services', 'feeding').'?periods='.$next)->assertOk()
            ->assertInertia(function ($page) use (&$p) { $p = $page->toArray()['props']['rows']; });
        $ids = collect($p)->pluck('id')->all();
        $this->assertContains(Qs::hash($a->user_id), $ids);
        $this->assertNotContains(Qs::hash($b->user_id), $ids);
    }
}
