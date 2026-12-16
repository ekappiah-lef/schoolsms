<?php

namespace Tests\Feature;

use App\Models\NotificationLog;
use App\Support\Notices;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class DeliveryTextTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
        config(['sms.allowlist' => 'nobody@example.test', 'mail.default' => 'array']);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    public function test_the_delivery_report_keeps_what_was_sent_but_never_a_password()
    {
        Notices::sms('0244000000', 'Fees reminder text');
        $log = NotificationLog::create(['channel' => 'sms', 'kind' => 'reminder', 'recipient' => '+233244000000', 'status' => 'failed']);
        $this->assertSame('Fees reminder text', $log->body);

        Notices::sms('0244000000', 'Password: secret');
        $this->assertNull(NotificationLog::create(['channel' => 'sms', 'kind' => 'login', 'recipient' => '0244000000', 'status' => 'sent'])->body);

        Notices::sms('0244000000', 'For someone else');
        $this->assertNull(NotificationLog::create(['channel' => 'sms', 'kind' => 'reminder', 'recipient' => '0200000000', 'status' => 'sent'])->body);

        Mail::to('parent@example.test')->send(new \App\Mail\Announcement('Test School', 'Fees reminder: Ama', "Dear parent,\nplease pay."));
        $body = NotificationLog::create(['channel' => 'email', 'kind' => 'reminder', 'recipient' => 'parent@example.test', 'status' => 'sent'])->body;
        $this->assertStringContainsString('Fees reminder: Ama', $body);
        $this->assertStringContainsString('please pay.', $body);
        $this->get(route('messages.delivery'))->assertStatus(302);
    }
}
