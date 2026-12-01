<?php

namespace Tests\Feature\Subscription;

use App\Enums\Plan;
use App\Models\BotUser;
use App\Models\Payment;
use App\Services\Payments\WebPayment\PaymentReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Nutgram\Laravel\Facades\Telegram;
use Tests\Concerns\SubscriptionHelpers;
use Tests\TestCase;

/**
 * Деньги не теряются, даже когда счёт уже закрыт: поздняя оплата, вторая попытка после отказа, «просрочен», который
 * поставили мы сами, и защита такого счёта от удаления и двойной выдачи тарифа.
 */
class PaymentRecoveryTest extends TestCase
{
    use RefreshDatabase;
    use SubscriptionHelpers;

    /** Что отвечает «банк» на GetState: null — не отвечает вовсе. */
    private ?array $bank = ['state' => '0'];

    private int $asked = 0;

    private ?Payment $current = null;

    protected function setUp(): void
    {
        parent::setUp();

        Telegram::fake();
        config(['webpayment.driver' => 'bank', 'webpayment.merchant_login' => '000555', 'webpayment.merchant_pass' => 'prod-secret', 'webpayment.is_test' => false]);

        Http::fake(function () {
            $this->asked++;

            if ($this->bank === null) {
                throw new ConnectionException('timeout');
            }

            return Http::response($this->paidSoapReply($this->current, $this->bank), 200);
        });
    }

    private function invoice(): Payment
    {
        return $this->current = $this->checkoutFor(BotUser::factory()->approved()->create(), Plan::Active);
    }

    private function expired(): Payment
    {
        $payment = $this->invoice();
        $this->travel(41)->minutes();
        $this->reconcile($payment);
        $this->assertSame(Payment::STATUS_EXPIRED, $payment->fresh()->status);

        return $payment->fresh();
    }

    private function reconcile(Payment $payment): Payment
    {
        return app(PaymentReconciler::class)->check($payment->fresh());
    }

    private function notify(Payment $payment): void
    {
        $this->post('/payment/result', $this->paidNotification($payment))->assertOk();
    }

    private function assertGranted(Payment $payment, int $times = 1): void
    {
        $this->assertSame(Payment::STATUS_PAID, $payment->fresh()->status);
        $this->assertSame(Plan::Active, $payment->botUser->fresh()->currentPlan());
        $this->assertSame($times, $payment->botUser->subscriptions()->count());
    }

    private function assertNotGranted(Payment $payment): void
    {
        $this->assertSame(Plan::None, $payment->botUser->fresh()->currentPlan());
        $this->assertSame(0, $payment->botUser->subscriptions()->count());
    }

    // ------------------------------------------------------------ 1. «Проверить в банке» всегда спрашивает банк

    public function test_recheck_of_an_expired_invoice_really_asks_the_bank_and_switches_the_plan_on(): void
    {
        $payment = $this->expired();
        $this->bank = ['state' => '1'];
        $before = $this->asked;

        $this->actingAsAdmin()->post(route('admin.payments.recheck', $payment))->assertSessionHas('success');

        $this->assertSame($before + 1, $this->asked);
        $this->assertGranted($payment);
    }

    public function test_the_admin_sees_what_the_bank_answered_just_now(): void
    {
        $payment = $this->expired();
        $this->bank = ['state' => '4', 'statedescription' => 'Платеж просрочен'];

        $this->actingAsAdmin()->post(route('admin.payments.recheck', $payment))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'Ответ банка сейчас: состояние 4 Платеж просрочен'));

        $this->bank = null;
        $this->actingAsAdmin()->post(route('admin.payments.recheck', $payment))
            ->assertSessionHas('error', fn (string $message) => str_contains($message, 'Банк не ответил'));
        $this->assertSame(Payment::STATUS_EXPIRED, $payment->fresh()->status);
    }

    // ------------------------------------------------------------ 2. «Оплачено» по закрытому счёту не выбрасывается

    public function test_a_paid_notification_for_a_closed_invoice_is_confirmed_with_the_bank_and_grants_the_plan(): void
    {
        foreach ([Payment::STATUS_EXPIRED, Payment::STATUS_CANCELLED, Payment::STATUS_FAILED] as $status) {
            $payment = $this->invoice();
            $payment->update(['status' => $status]);
            $this->bank = ['state' => '1'];

            $this->notify($payment);

            $this->assertGranted($payment);
            $this->assertTrue($payment->fresh()->bankReportedPaid(), 'оповещение сохранено');
        }
    }

    public function test_when_the_bank_reported_paid_but_now_says_expired_the_invoice_waits_for_a_human(): void
    {
        $payment = $this->expired();
        $this->bank = ['state' => '4'];

        $this->notify($payment);

        $fresh = $payment->fresh();
        $this->assertSame(Payment::STATUS_VERIFYING, $fresh->status);
        $this->assertStringContainsString('оплачено', $fresh->payload['anomaly']);
        $this->assertNotGranted($payment);
    }

    // ------------------------------------------------------------ 3. Отказ и «истёк» не окончательны

    public function test_a_successful_second_attempt_after_a_failed_one_is_not_lost(): void
    {
        $payment = $this->invoice();
        $this->post('/payment/result', $this->failedNotification($payment))->assertOk();
        $this->assertSame(Payment::STATUS_FAILED, $payment->fresh()->status);

        $this->bank = ['state' => '1'];
        $this->notify($payment);

        $this->assertGranted($payment);
    }

    public function test_the_background_check_keeps_asking_about_closed_invoices_for_a_few_days(): void
    {
        $payment = $this->expired();
        $reconciler = app(PaymentReconciler::class);

        $this->assertSame(0, $reconciler->reconcileOpen(), 'только что проверяли');

        $this->travel(31)->minutes();
        $this->bank = ['state' => '1'];
        $this->assertSame(1, $reconciler->reconcileOpen());

        $this->assertGranted($payment);
    }

    public function test_old_closed_invoices_are_left_alone(): void
    {
        $this->expired();
        $this->travel(4)->days();
        $before = $this->asked;

        $this->assertSame(0, app(PaymentReconciler::class)->reconcileOpen());
        $this->assertSame($before, $this->asked);
    }

    public function test_returning_from_the_bank_to_a_closed_invoice_checks_it_again(): void
    {
        $payment = $this->expired();
        $this->bank = ['state' => '1'];

        $this->asParticipant($payment->botUser)
            ->get(route('account.subscription.success', ['invoiceid' => $payment->invoice_id]))
            ->assertRedirect(route('account.index'));

        $this->assertGranted($payment);
    }

    // ------------------------------------------------------------ 4. «Проверяется» не закрывается по таймеру

    public function test_an_invoice_the_bank_reported_paid_never_expires_by_itself(): void
    {
        $payment = $this->invoice();
        $this->notify($payment);
        $this->assertSame(Payment::STATUS_VERIFYING, $payment->fresh()->status);

        $this->travel(2)->days();
        $this->reconcile($payment);
        $this->assertSame(Payment::STATUS_VERIFYING, $payment->fresh()->status);

        // Даже поздний «fail» его не закрывает и не стирает память об оплате.
        $this->post('/payment/result', $this->failedNotification($payment))->assertOk();
        $this->assertSame(Payment::STATUS_VERIFYING, $payment->fresh()->status);
        $this->assertTrue($payment->fresh()->bankReportedPaid());

        $this->bank = ['state' => '1'];
        $this->assertSame(1, app(PaymentReconciler::class)->reconcileOpen());
        $this->assertGranted($payment);
    }

    // ------------------------------------------------------------ 5. Двойная выдача и удаление

    public function test_the_plan_is_granted_once_however_many_times_the_payment_is_confirmed(): void
    {
        $payment = $this->expired();
        $stale = $payment->fresh();
        $this->bank = ['state' => '1'];

        $this->reconcile($payment);
        app(PaymentReconciler::class)->check($stale);
        $this->notify($payment);
        $this->actingAsAdmin()->post(route('admin.payments.recheck', $payment));
        $this->actingAsAdmin()->post(route('admin.payments.confirm', $payment))->assertStatus(422);

        $this->assertGranted($payment, times: 1);
    }

    public function test_a_wrong_sum_still_grants_nothing_on_a_closed_invoice(): void
    {
        $payment = $this->expired();
        $this->bank = ['state' => '1', 'sum' => '100'];

        $this->reconcile($payment);

        $this->assertSame(Payment::STATUS_VERIFYING, $payment->fresh()->status);
        $this->assertNotGranted($payment);
    }

    public function test_an_unconfirmed_closed_invoice_cannot_be_deleted_at_once(): void
    {
        // Банк отвечал «не оплачен», а «истёк» поставили мы сами: это не подтверждение.
        $payment = $this->expired();
        $this->assertFalse($payment->isDeletable());
        $this->actingAsAdmin()->delete(route('admin.payments.destroy', $payment))->assertSessionHas('error');
        $this->assertModelExists($payment);

        // Банк подтвердил «просрочен»: удалить можно.
        $this->bank = ['state' => '4'];
        $this->reconcile($payment);
        $this->assertTrue($payment->fresh()->isDeletable());
    }

    public function test_after_the_recheck_period_an_unconfirmed_invoice_can_be_deleted_but_a_reported_paid_one_cannot(): void
    {
        $quiet = $this->expired();
        $reported = $this->invoice();
        $reported->update(['status' => Payment::STATUS_EXPIRED, 'checked_at' => now(), 'bank_state' => 4, 'payload' => ['result' => ['status' => 'paid']]]);

        $this->travel(4)->days();

        $this->assertTrue($quiet->fresh()->isDeletable());
        $this->assertFalse($reported->fresh()->isDeletable());
    }
}
