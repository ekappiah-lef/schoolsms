<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The text of each SMS, email and WhatsApp, for the delivery report. */
class NotificationLogBody extends Migration
{
    public function up()
    {
        if (!Schema::hasColumn('notification_logs', 'body')) {
            Schema::table('notification_logs', function (Blueprint $t) {
                $t->text('body')->nullable()->after('recipient');
            });
        }
    }

    public function down()
    {
        Schema::table('notification_logs', function (Blueprint $t) {
            $t->dropColumn('body');
        });
    }
}
