<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The one-time discount ("next term only" types, e.g. 5% early payment) a bill was given, and how much it took off. */
class OnceDiscountOnBills extends Migration
{
    public function up()
    {
        Schema::table('payment_records', function (Blueprint $t) {
            $t->unsignedInteger('once_discount_id')->nullable()->after('early_discount');
            $t->decimal('once_discount', 12, 2)->default(0)->after('once_discount_id');
        });
    }

    public function down()
    {
        Schema::table('payment_records', function (Blueprint $t) { $t->dropColumn(['once_discount_id', 'once_discount']); });
    }
}
