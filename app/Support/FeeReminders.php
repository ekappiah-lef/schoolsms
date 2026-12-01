<?php

namespace App\Support;

use App\Helpers\Qs;
use App\Models\NotificationLog;
use App\Models\StudentRecord;
use Illuminate\Support\Facades\DB;

/** The fees reminder to the parents of a student who owes (this term plus anything brought forward), by SMS and email. */
class FeeReminders
{
    /** Returns null when the student owes nothing, otherwise the number of messages sent (0: no contact, demo mode or failed). */
    public static function send(StudentRecord $sr): ?int
    {
        if (!$sr->user) return null;
        $owed = Money::r(Fees::termInvoice($sr->user_id)['total']);
        if ($owed <= 0) return null;
        $to = Notices::recipients($sr);
        $school = Qs::getSystemName();
        $parent = optional($sr->my_parent)->name ? strtok($sr->my_parent->name, ' ') : 'Parent';
        $link = Notices::statementUrl($sr->user_id);
        $body = "Dear {$parent}, this is a reminder that GHS ".Money::fmt($owed)." is outstanding on {$sr->user->name}'s school fees. "
            ."See the statement and pay here: {$link} If you have already paid, please contact Administrator. — {$school}";
        $sent = 0;
        foreach (array_unique($to['phones']) as $p) $sent += self::log($sr->user_id, 'sms', $p, Notices::sms($p, $body));
        foreach (array_unique($to['emails']) as $e) $sent += self::log($sr->user_id, 'email', $e, Notices::email($e, "Fees reminder: {$sr->user->name}", $body));

        return $sent;
    }

    /** Students reminded: everyone not graduated or exited (a deactivated student's fees continue). */
    public static function students()
    {
        return StudentRecord::where('grad', 0)->with(['user', 'my_parent'])->orderBy('id');
    }

    public static function done(): void
    {
        DB::table('settings')->updateOrInsert(['type' => 'fee_reminders_last'], ['description' => today()->toDateString()]);
    }

    protected static function log(int $studentId, string $channel, string $to, ?string $error): int
    {
        NotificationLog::create(['student_id' => $studentId, 'channel' => $channel, 'kind' => 'reminder', 'recipient' => $to,
            'status' => $error ? 'failed' : 'sent', 'error' => $error ? mb_substr($error, 0, 1000) : null, 'sent_by' => \Illuminate\Support\Facades\Auth::id()]);

        return $error ? 0 : 1;
    }
}
