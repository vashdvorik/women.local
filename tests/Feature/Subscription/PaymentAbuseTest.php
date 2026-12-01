<?php

namespace Tests\Feature\Subscription;

use App\Enums\Plan;
use App\Models\BotUser;
use App\Models\Payment;
use App\Services\Payments\WebPayment\PaymentReconciler;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nutgram\Laravel\Facades\Telegram;
use Tests\Concerns\SubscriptionHelpers;
use Tests\TestCase;

/**
 * Участница действует не по сценарию: открывает несколько счетов, платит старые, обновляет страницы, платит после
 * того, как обстоятельства изменились. Деньги не должны давать лишнего и не должны пропадать молча: спорное ждёт
 * администратора.
 */
class PaymentAbuseTest extends TestCase
{
    use RefreshDatabase;
    use SubscriptionHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        Telegram::fake();
        config(['webpayment.driver' => 'fake', 'webpayment.is_test' => true]);
        $this->registerFakeBank();
    }

    private function member(): BotUser
    {
        return BotUser::factory()->approved()->create();
    }

    /** «Банк» подтверждает оплату этого счёта (имитатор). */
    private function pay(Payment $payment): Payment
    {
        $payment = $payment->fresh();
        $payment->update(['payload' => array_merge($payment->payload ?? [], ['fake' => ['state' => 1]])]);

        return app(PaymentReconciler::class)->check($payment->fresh());
    }

    /** Участница, у которой Community уже оплачен через банк месяц назад. */
    private function paidCommunity(): BotUser
    {
        $user = $this->member();
        $this->pay($this->checkoutFor($user, Plan::Community));
        $this->travel(30)->days();

        return $user->fresh();
    }

    private function assertHeld(Payment $payment, string $why): void
    {
        $fresh = $payment->fresh();
        $this->assertSame(Payment::STATUS_VERIFYING, $fresh->status);
        $this->assertStringContainsString($why, $fresh->payload['anomaly']);
        $this->assertNull($fresh->subscription, 'тариф по спорному счёту сам не включается');
    }

    // ---------------------------------------------------------------- переход на тариф выше

    public function test_the_same_discount_cannot_be_used_by_two_invoices(): void
    {
        $user = $this->paidCommunity();
        $active = $this->checkoutFor($user, Plan::Active);
        $private = $this->checkoutFor($user, Plan::Private);
        $this->assertLessThan(Plan::Private->priceKopecks(), $private->amount, 'оба счёта со скидкой за остаток');

        $this->pay($private);
        $this->assertSame(Payment::STATUS_PAID, $private->fresh()->status);

        $this->pay($active);
        $this->assertHeld($active, 'выше');
    }

    public function test_two_discounted_upgrades_paid_lowest_first_hold_the_second_one(): void
    {
        $user = $this->paidCommunity();
        $active = $this->checkoutFor($user, Plan::Active);
        $private = $this->checkoutFor($user, Plan::Private);

        $this->pay($active);
        $this->pay($private);

        $this->assertHeld($private, 'зачтённый');
    }

    public function test_a_discount_does_not_survive_the_plan_being_closed_by_the_administrator(): void
    {
        $user = $this->paidCommunity();
        $upgrade = $this->checkoutFor($user, Plan::Active);

        app(SubscriptionService::class)->revoke($user);
        $this->pay($upgrade);

        $this->assertHeld($upgrade, 'зачтённый');
    }

    public function test_manual_confirmation_of_an_upgrade_also_uses_up_the_credited_period(): void
    {
        $user = $this->paidCommunity();
        $upgrade = $this->checkoutFor($user, Plan::Active);

        $this->actingAsAdmin()->post(route('admin.payments.confirm', $upgrade))->assertSessionHas('success');

        $this->assertSame(0, $user->subscriptions()->where('plan', 'community')->where('ends_at', '>', now())->count());
    }

    // ---------------------------------------------------------------- обстоятельства изменились

    public function test_an_old_cheaper_invoice_paid_after_a_higher_plan_waits_for_the_administrator(): void
    {
        $user = $this->member();
        $community = $this->checkoutFor($user, Plan::Community);
        $this->pay($this->checkoutFor($user, Plan::Private));

        $this->pay($community);

        $this->assertHeld($community, 'выше');
    }

    public function test_money_from_a_blocked_participant_waits_for_the_administrator(): void
    {
        $user = $this->member();
        $payment = $this->checkoutFor($user, Plan::Active);
        $user->forceFill(['status' => BotUser::STATUS_REJECTED])->save();

        $this->pay($payment);

        $this->assertHeld($payment, 'заблокирована');
    }

    public function test_a_test_invoice_cannot_buy_a_plan_after_the_shop_went_live(): void
    {
        $payment = $this->checkoutFor($this->member(), Plan::Active);
        config(['webpayment.is_test' => false]);

        $this->pay($payment);

        $this->assertHeld($payment, 'тестовый');
    }

    public function test_a_held_payment_is_never_granted_later_by_itself_but_the_admin_can_confirm_it(): void
    {
        $user = $this->member();
        $community = $this->checkoutFor($user, Plan::Community);
        $this->pay($this->checkoutFor($user, Plan::Private));
        $this->pay($community);

        // Высший тариф закончился: спорный счёт сам всё равно не срабатывает (деньги могли уже вернуть).
        app(SubscriptionService::class)->revoke($user);
        $this->travel(1)->hours();
        app(PaymentReconciler::class)->reconcileOpen();
        $this->assertHeld($community, 'выше');

        $this->actingAsAdmin()->post(route('admin.payments.confirm', $community))->assertSessionHas('success');
        $this->assertSame(Plan::Community, $user->fresh()->currentPlan());
        $this->assertArrayNotHasKey('anomaly', $community->fresh()->payload);
    }

    // ---------------------------------------------------------------- повторы, обновления, подделки

    public function test_after_the_admin_closed_access_old_notifications_do_not_bring_it_back(): void
    {
        $user = $this->member();
        $payment = $this->checkoutFor($user, Plan::Active);
        $this->pay($payment);
        app(SubscriptionService::class)->revoke($user);

        $this->post('/payment/result', $this->paidNotification($payment->fresh()))->assertOk();
        $this->post('/payment/result', $this->failedNotification($payment->fresh()))->assertOk();
        $this->asParticipant($user)->get(route('account.subscription.success', ['invoiceid' => $payment->invoice_id]));

        $this->assertSame(Payment::STATUS_PAID, $payment->fresh()->status);
        $this->assertSame(Plan::None, $user->fresh()->currentPlan());
    }

    public function test_manual_confirmation_followed_by_the_bank_notification_grants_once(): void
    {
        $user = $this->member();
        $payment = $this->checkoutFor($user, Plan::Active);

        $this->actingAsAdmin()->post(route('admin.payments.confirm', $payment))->assertSessionHas('success');
        $this->post('/payment/result', $this->paidNotification($payment->fresh()))->assertOk();

        $this->assertSame(1, $user->subscriptions()->count());
    }

    public function test_refreshing_the_result_page_does_not_hammer_the_bank(): void
    {
        $user = $this->member();
        $payment = $this->checkoutFor($user, Plan::Active);

        $this->asParticipant($user)->get(route('account.subscription.success', ['invoiceid' => $payment->invoice_id]))->assertOk();
        $first = $payment->fresh()->checked_at;

        $this->travel(3)->seconds();
        $this->asParticipant($user)->get(route('account.subscription.success', ['invoiceid' => $payment->invoice_id]))->assertOk();
        $this->assertTrue($payment->fresh()->checked_at->equalTo($first), 'второй раз подряд банк не спрашиваем');

        $this->travel(30)->seconds();
        $this->asParticipant($user)->get(route('account.subscription.success', ['invoiceid' => $payment->invoice_id]))->assertOk();
        $this->assertTrue($payment->fresh()->checked_at->gt($first));
    }

    public function test_pressing_pay_late_in_the_life_of_an_invoice_gives_a_fresh_one(): void
    {
        $user = $this->member();
        $first = $this->checkoutFor($user, Plan::Active);

        $this->travel(5)->minutes();
        $this->assertTrue($first->is($this->checkoutFor($user, Plan::Active)));

        // Осталось меньше половины срока: на ввод карты и подтверждение времени может не хватить.
        $this->travel(15)->minutes();
        $this->assertFalse($first->is($this->checkoutFor($user, Plan::Active)));
    }

    public function test_garbage_sent_to_the_notification_address_changes_nothing(): void
    {
        $payment = $this->checkoutFor($this->member(), Plan::Active);

        foreach ([
            ['invoiceid' => ['a'], 'status' => ['paid'], 'date' => ['x'], 'signature' => ['y']],
            ['invoiceid' => $payment->invoice_id, 'status' => 'paid', 'date' => '01012026', 'signature' => str_repeat('a', 5000)],
            ['invoiceid' => "' or 1=1 --", 'status' => 'paid', 'date' => '01012026', 'signature' => md5('x')],
        ] as $input) {
            $this->post('/payment/result', $input)->assertStatus(400);
        }

        $this->assertSame(Payment::STATUS_PENDING, $payment->fresh()->status);
    }
}
