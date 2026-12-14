<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A discount type can come off every school fee item except P.T.A dues (staff children), not only tuition. */
class DiscountExceptPta extends Migration
{
    public function up()
    {
        if (Schema::hasColumn('fee_discounts', 'except_pta')) return;
        Schema::table('fee_discounts', function (Blueprint $t) {
            $t->boolean('except_pta')->default(false)->after('next_term_only');
        });
    }

    public function down()
    {
        Schema::table('fee_discounts', function (Blueprint $t) {
            $t->dropColumn('except_pta');
        });
    }
}
