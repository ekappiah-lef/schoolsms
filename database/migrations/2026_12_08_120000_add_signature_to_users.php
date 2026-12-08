<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A staff member's signature (PNG data URI), printed on report cards. */
class AddSignatureToUsers extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('users', 'signature')) {
            Schema::table('users', function (Blueprint $t) {
                $t->mediumText('signature')->nullable();
            });
        }
    }

    public function down()
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('signature');
        });
    }
}
