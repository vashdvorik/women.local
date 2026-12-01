<?php

namespace Tests\Feature\Subscription;

use App\Enums\Plan;
use App\Models\BotUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Nutgram\Laravel\Facades\Telegram;
use Tests\Concerns\SubscriptionHelpers;
use Tests\TestCase;

/** Журнал платежей: по нему видно, что происходило со счётом, и в нём нет секретов. */
class PaymentLogTest extends TestCase
{
    use RefreshDatabase;
    use SubscriptionHelpers;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        Telegram::fake();
        config(['webpayment.driver' => 'fake', 'webpayment.is_test' => true]);
        $this->registerFakeBank();

        $this->file = storage_path('framework/testing/payments-test.log');
        @unlink($this->file);
        config(['logging.channels.payments' => ['driver' => 'single', 'path' => $this->file, 'level' => 'info']]);
        Log::forgetChannel('payments');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        Log::forgetChannel('payments');

        parent::tearDown();
    }

    private function log(): string
    {
        return is_file($this->file) ? (string) file_get_contents($this->file) : '';
    }

    public function test_the_whole_life_of_an_invoice_is_written_down(): void
    {
        $user = BotUser::factory()->approved()->create();
        $payment = $this->checkoutFor($user, Plan::Active);
        $payment->update(['payload' => ['fake' => ['state' => 1]]]);

        $this->post('/payment/result', ['invoiceid' => $payment->invoice_id, 'status' => 'paid', 'date' => '01012026', 'signature' => 'wrong'])->assertStatus(400);
        $this->post('/payment/result', $this->paidNotification($payment))->assertOk();
        $this->asParticipant($user)->get(route('account.subscription.success', ['invoiceid' => $payment->invoice_id]));
        $this->actingAsAdmin()->post(route('admin.payments.recheck', $payment));

        $log = $this->log();

        $this->assertStringContainsString('checkout.created', $log);
        $this->assertStringContainsString($payment->invoice_id, $log);
        $this->assertStringContainsString('"outcome":"bad_signature"', $log, 'неверное оповещение записано');
        $this->assertStringContainsString('"outcome":"ok"', $log);
        $this->assertStringContainsString('bank.check', $log);
        $this->assertStringContainsString('"source":"callback"', $log);
        $this->assertStringContainsString('"status_before":"verifying","status_after":"paid","plan_granted":true', $log);
        $this->assertStringContainsString('return', $log);
    }

    public function test_the_log_has_no_secrets(): void
    {
        $payment = $this->checkoutFor(BotUser::factory()->approved()->create(), Plan::Active);
        $notification = $this->paidNotification($payment);
        $this->post('/payment/result', $notification);

        $log = $this->log();

        $this->assertNotSame('', $log);
        $this->assertStringNotContainsString((string) config('webpayment.merchant_pass'), $log);
        $this->assertStringNotContainsString($notification['signature'], $log);
    }

    public function test_a_broken_log_never_breaks_the_payment(): void
    {
        config(['logging.channels.payments' => ['driver' => 'single', 'path' => '/nonexistent-dir/that/cannot/be/written.log', 'level' => 'info']]);
        Log::forgetChannel('payments');

        $payment = $this->checkoutFor(BotUser::factory()->approved()->create(), Plan::Active);

        $this->post('/payment/result', $this->paidNotification($payment))->assertOk();
    }
}
