<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Roles and permissions: one built-in role per user type (super admin, teacher …) and roles a school makes,
 * each based on a built-in one. permissions = {permission: "off" | "view"}; anything not listed is unchanged.
 */
class CreateRolesTable extends Migration
{
    public function up()
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->increments('id');
            $t->string('name', 60);
            $t->string('base', 30);
            $t->boolean('builtin')->default(false);
            $t->text('permissions')->nullable();
            $t->timestamps();
        });
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('role_id')->nullable()->after('user_type');
        });
        \App\Support\Permissions::seed();
    }

    public function down()
    {
        Schema::table('users', function (Blueprint $t) {
            $t->dropColumn('role_id');
        });
        Schema::dropIfExists('roles');
    }
}
