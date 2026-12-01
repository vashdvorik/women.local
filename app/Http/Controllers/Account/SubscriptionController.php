<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Enums\Plan;
use App\Http\Controllers\Controller;
use App\Models\BotUser;
use App\Services\Payments\WebPayment\Checkout;
use App\Services\Payments\WebPayment\PaymentReconciler;
use App\Services\Payments\WebPayment\PaymentsUnavailable;
use App\Services\Subscriptions\PlanPurchase;
use App\Support\PaymentLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Подписка в кабинете: страница тарифов, оформление оплаты и возврат из банка.
 * Страницы общие для всех четырёх тем кабинета (они подключают макет текущей темы), поэтому лежат в
 * resources/views/account/subscription.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private readonly Checkout $checkout,
        private readonly PaymentReconciler $reconciler,
        private readonly PlanPurchase $purchase,
    ) {}

    /** «Подписка»: три тарифа, текущий отмечен, ниже история оплат. */
    public function show(): View
    {
        $user = $this->user();

        return view('account.subscription.plans', [
            'user' => $user,
            'current' => $user->currentPlan(),
            'payments' => $user->payments()->latest('id')->limit(10)->get(),
            'testMode' => (bool) config('webpayment.is_test'),
            'popular' => \App\Models\SiteSetting::popularPlan(),
        ]);
    }

    /**
     * «Оплатить»: создаёт счёт и отдаёт страницу, которая сама отправляет участницу на платёжный сайт банка.
     * Цена и срок берутся из настроек по тарифу, а не из запроса: подменить сумму из браузера нельзя.
     */
    public function checkout(Request $request): View|RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::in(array_map(fn (Plan $plan): string => $plan->value, Plan::paid()))],
        ], [
            'plan.required' => __('subscription.errors.invalid_plan'),
            'plan.in' => __('subscription.errors.invalid_plan'),
        ]);

        $plan = Plan::from($data['plan']);

        // Покупка закрытого тарифа — только после того, как менеджер открыл её лично (иначе «Оставить заявку»).
        if (! $this->purchase->canBuy($this->user(), $plan)) {
            return redirect()->route('account.subscription')->with('error', __('participant.plans.request_hint'));
        }

        try {
            $payment = $this->checkout->begin($this->user(), $plan);
        } catch (PaymentsUnavailable $e) {
            return redirect()->route('account.subscription')->with('error', $e->getMessage());
        }

        // Банк может вернуть участницу без номера счёта в запросе — тогда страница результата найдёт счёт по сессии.
        session(['payment_invoice' => $payment->invoice_id]);

        return view('account.subscription.redirect', [
            'url' => $this->checkout->startUrl($payment),
            'fields' => $this->checkout->fields($payment),
        ]);
    }

    /**
     * Страница, на которую банк возвращает участницу после оплаты (SuccessURL) или отказа (FailURL).
     *
     * Что написано в адресе, значения не имеет: статус берётся только из нашей базы, а если счёт ещё не закрыт,
     * мы сами спрашиваем банк (GetState). Искать можно только свои счета.
     */
    public function result(Request $request): View|RedirectResponse
    {
        $user = $this->user();

        $invoice = (string) ($request->input('invoiceid') ?? $request->input('InvoiceId') ?? $request->input('nivid') ?? session('payment_invoice', ''));
        $payment = $invoice !== '' ? $user->payments()->where('invoice_id', $invoice)->first() : null;

        // Спрашиваем банк и по закрытому без оплаты счёту: участница могла заплатить уже после того, как он закрылся.
        // Не чаще раза в 20 секунд на счёт: страницу можно обновлять сколько угодно.
        if ($payment !== null && ! $payment->isPaid() && Cache::add('payment-result-check:'.$payment->id, true, now()->addSeconds(20))) {
            $payment = $this->reconciler->check($payment, 'return');
        }

        PaymentLog::event('return', ['invoice' => $invoice !== '' ? mb_substr($invoice, 0, 32) : null, 'user' => $user->id, 'status' => $payment?->status, 'page' => $request->routeIs('account.subscription.fail') ? 'fail' : 'success']);

        $state = match (true) {
            $payment === null => 'unknown',
            $payment->isPaid() => 'paid',
            $payment->isOpen() => 'processing',
            default => 'failed',
        };

        // Оплата прошла: сразу в кабинет, а «Оплата прошла» показывает всплывающее окно на главной (account/home.blade.php).
        // Переход нужен ещё и затем, чтобы меню и доступы собрались уже с новым пакетом.
        if ($state === 'paid') {
            $fresh = $user->fresh();

            return redirect()->route('account.index')->with('payment_paid', [
                'plan' => $payment->planEnum()->title(),
                'date' => $fresh->plan_ends_at?->format('d.m.Y'),
            ]);
        }

        return view('account.subscription.result', [
            'user' => $user->fresh(),
            'payment' => $payment,
            'state' => $state,
        ]);
    }

    private function user(): BotUser
    {
        /** @var BotUser $user */
        $user = view()->shared('accountUser');

        return $user;
    }
}
