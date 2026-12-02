<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A report design can belong to some classes of a class type (e.g. Reception, scored, inside Preschool). */
class ReportDesignsForClasses extends Migration
{
    public function up()
    {
        DB::statement('ALTER TABLE report_templates MODIFY class_type_id INT UNSIGNED NULL');
        Schema::table('report_templates', function (Blueprint $t) {
            $t->string('name', 60)->nullable()->after('class_type_id');
            $t->text('class_ids')->nullable()->after('name');
        });
    }

    public function down()
    {
        DB::table('report_templates')->whereNull('class_type_id')->delete();
        Schema::table('report_templates', function (Blueprint $t) {
            $t->dropColumn(['name', 'class_ids']);
        });
        DB::statement('ALTER TABLE report_templates MODIFY class_type_id INT UNSIGNED NOT NULL');
    }
}
