<?php

namespace App\Console\Commands;

use App\Helpers\Qs;
use App\Models\NotificationLog;
use App\Models\StudentRecord;
use App\Support\Fees;
use App\Support\Money;
use App\Support\Notices;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Reminds the parents of every student who owes fees (this term plus anything brought forward), with the amount
 * and a link to the statement. Runs every morning and sends as often as Settings → Fee reminders says
 * (every 7, 14 or 30 days; off by default). --now sends straight away.
 */
class SendFeeReminders extends Command
{
    protected $signature = 'fees:remind {--now : Send now, whatever the schedule}';

    protected $description = 'Remind parents of students who owe fees (as often as Settings → Fee reminders)';

    public function handle()
    {
        $every = (int) Qs::getSetting('fee_reminders');
        $last = Qs::getSetting('fee_reminders_last');
        if (!$this->option('now')) {
            if (!$every) {
                $this->line('Fee reminders are off (Settings).');
                return 0;
            }
            // A term opened early for fees: no reminders before the term itself starts.
            $term = \App\Support\SchoolCalendar::current();
            if ($term && $term->starts_on && $term->starts_on->gt(today())) {
                $this->line('Next reminders from '.$term->starts_on->toDateString().', when the term starts.');
                return 0;
            }
            if ($last && \Carbon\Carbon::parse($last)->addDays($every)->gt(today())) {
                $this->line("Next reminders on ".\Carbon\Carbon::parse($last)->addDays($every)->toDateString().'.');
                return 0;
            }
        }

        $parents = $messages = 0;
        foreach (\App\Support\FeeReminders::students()->get() as $sr) {
            $sent = \App\Support\FeeReminders::send($sr);
            if ($sent === null) continue;
            $parents++;
            $messages += $sent;
        }
        \App\Support\FeeReminders::done();
        $this->info("Fee reminders: {$parents} students owing, {$messages} messages sent.");

        return 0;
    }
}
