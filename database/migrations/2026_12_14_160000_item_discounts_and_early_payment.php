<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Discount types carry a percentage for each fee item, service and shop item (rates), and one can be the staff
 * children's type. Early payment: what came off a bill for paying by the date is kept apart from its discount.
 */
class ItemDiscountsAndEarlyPayment extends Migration
{
    public function up()
    {
        Schema::table('fee_discounts', function (Blueprint $t) {
            $t->text('rates')->nullable()->after('percent');
            $t->boolean('staff')->default(false)->after('next_term_only');
        });
        // "Everything except P.T.A" types become the staff children's type, with a rate on each school fee item.
        foreach (DB::table('fee_discounts')->where('except_pta', 1)->get() as $d) {
            $keys = ['tuition', 'extracurricular', 'medical', 'toiletries', 'maintenance', 'mock', 'admission'];
            DB::table('fee_discounts')->where('id', $d->id)->update(['staff' => 1, 'rates' => json_encode(array_fill_keys($keys, (float) $d->percent))]);
        }
        Schema::table('fee_discounts', function (Blueprint $t) {
            $t->dropColumn('except_pta');
        });
        Schema::table('payment_records', function (Blueprint $t) {
            $t->decimal('early_discount', 12, 2)->default(0)->after('discount_fixed');
        });
        Schema::table('optional_fee_charges', function (Blueprint $t) {
            $t->decimal('discount', 12, 2)->default(0)->after('amount');
        });
    }

    public function down()
    {
        Schema::table('optional_fee_charges', function (Blueprint $t) { $t->dropColumn('discount'); });
        Schema::table('payment_records', function (Blueprint $t) { $t->dropColumn('early_discount'); });
        Schema::table('fee_discounts', function (Blueprint $t) { $t->boolean('except_pta')->default(false); });
        DB::table('fee_discounts')->where('staff', 1)->update(['except_pta' => 1]);
        Schema::table('fee_discounts', function (Blueprint $t) { $t->dropColumn(['rates', 'staff']); });
    }
}
