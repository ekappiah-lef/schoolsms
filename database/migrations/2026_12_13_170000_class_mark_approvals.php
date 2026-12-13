<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks are submitted and approved for a whole class section (exam, class, section, year), not per subject.
 * A section whose subjects were all approved one by one, with nothing missing, starts as approved.
 */
class ClassMarkApprovals extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('class_mark_approvals')) {
            Schema::create('class_mark_approvals', function (Blueprint $table) {
                $table->increments('id');
                $table->unsignedInteger('exam_id');
                $table->unsignedInteger('my_class_id');
                $table->unsignedInteger('section_id');
                $table->string('year', 20);
                $table->string('status', 12);
                $table->unsignedInteger('submitted_by')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->unsignedInteger('reviewed_by')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('returned')->nullable();   // {student id: what to correct}; 0 = the whole class
                $table->text('history')->nullable();
                $table->timestamps();
                $table->unique(['exam_id', 'my_class_id', 'section_id', 'year'], 'class_mark_approvals_sheet');
            });
        }
        \App\Support\MarkApprovals::adoptSubjectApprovals();
    }

    public function down()
    {
        Schema::dropIfExists('class_mark_approvals');
    }
}
