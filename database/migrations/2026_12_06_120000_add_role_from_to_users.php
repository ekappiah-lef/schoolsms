<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A member of a school-made role keeps the user type they had before, to go back to when they leave it. */
class AddRoleFromToUsers extends Migration
{
    public function up()
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role_from', 30)->nullable()->after('role_id');
        });
    }

    public function down()
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('role_from');
        });
    }
}
