<?php

declare(strict_types=1);

namespace App\Services\Payments\WebPayment;

use App\Models\Payment;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionNotifier;
use App\Services\Subscriptions\SubscriptionService;
use Illuminate\Support\Facades\DB;
use App\Support\PaymentLog;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Сверяет счёт с банком и, когда банк подтвердил оплату, включает тариф.
 *
 * Документ банка требует: оповещению ResultURL и перенаправлению на SuccessURL нельзя верить само по себе,
 * оплату нужно подтвердить запросом GetState. Поэтому тариф включается только здесь, и только если банк ответил
 * «оплачен», а сумма, валюта и признак теста совпали с нашим счётом.
 *
 * Окончателен только статус «оплачен». «Не оплачен», «отменён» и «истёк» — это то, что было известно на тот момент:
 * участница могла оплатить в последнюю минуту или со второй попытки, а банк — подтвердить позже. Поэтому такие
 * счета можно перепроверить (кнопкой в админке) и сами они перепроверяются ещё несколько дней.
 *
 * Метод apply() безопасно вызывать сколько угодно раз и одновременно (ResultURL, страница «Успешно», фоновая
 * сверка): строка платежа блокируется, второй вызов видит уже оплаченный счёт и ничего не делает.
 */
final class PaymentReconciler
{
    /** Через сколько минут после конца жизни счёта «ждёт оплаты» превращается в «истёк». */
    private const EXPIRY_GRACE_MINUTES = 10;

    /** Как часто фоновая сверка заново спрашивает банк по одному закрытому без оплаты счёту. */
    private const RECHECK_PAUSE_MINUTES = 30;

    public function __construct(
        private readonly Gateway $gateway,
        private readonly SubscriptionService $subscriptions,
        private readonly SubscriptionNotifier $notifier,
    ) {}

    /**
     * Спрашивает банк и применяет ответ. Сбой связи оставляет счёт как есть: его перепроверит фоновая сверка.
     *
     * @param  string  $source  кто спросил (для журнала платежей): callback, return, cron, admin:N, system
     */
    public function check(Payment $payment, string $source = 'system'): Payment
    {
        if ($payment->isPaid()) {
            return $payment;
        }

        try {
            $state = $this->gateway->getState($payment);
        } catch (GatewayException $e) {
            $this->remember($payment, ['last_error' => $e->getMessage()]);
            PaymentLog::event('bank.check.failed', ['invoice' => $payment->invoice_id, 'source' => $source, 'status' => $payment->status, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            Log::warning('Web-платёж: не удалось проверить счёт в банке', ['invoice' => $payment->invoice_id, 'error' => $e->getMessage()]);

            return $payment->refresh();
        }

        return $this->apply($payment, $state, $source);
    }

    public function apply(Payment $payment, BankState $state, string $source = 'system'): Payment
    {
        $activated = null;
        $before = $payment->status;

        $payment = DB::transaction(function () use ($payment, $state, &$activated): Payment {
            /** @var Payment $locked */
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            if ($locked->isPaid()) {
                return $locked;
            }

            $wasClosed = $locked->isClosedUnpaid();

            $locked->checked_at = now();
            $payload = $locked->payload ?? [];
            $payload['bank_state'] = $state->raw !== [] ? $state->raw : ['found' => $state->found, 'message' => $state->message];
            unset($payload['last_error']);
            $locked->payload = $payload;

            // Платёж уже отдан на решение администратора (деньги могли вернуть): сам он больше не включается и не
            // закрывается, запоминаем только свежий ответ банка.
            if (isset($payload['hold'])) {
                if ($state->found) {
                    $locked->bank_state = $state->state;
                }

                $locked->save();

                return $locked;
            }

            if (! $state->found) {
                $this->expireIfStale($locked);
                $locked->save();

                return $locked;
            }

            $locked->bank_state = $state->state;

            if ($state->isPaid()) {
                $problem = $this->mismatch($locked, $state);

                if ($problem !== null) {
                    // Банк говорит «оплачен», но данные не сходятся с нашим счётом: тариф не включаем, разбирается человек.
                    $payload['anomaly'] = $problem;
                    $locked->payload = $payload;
                    $locked->status = Payment::STATUS_VERIFYING;
                    $locked->save();
                    Log::critical('Web-платёж: банк подтвердил оплату, но данные счёта не совпали', ['invoice' => $locked->invoice_id, 'problem' => $problem]);

                    return $locked;
                }

                $hold = $this->holdReason($locked);

                if ($hold !== null) {
                    $payload['hold'] = $payload['anomaly'] = $hold;
                    $locked->payload = $payload;
                    $locked->status = Payment::STATUS_VERIFYING;
                    $locked->rrn = $state->rrn ?? $locked->rrn;
                    $locked->last_digits = $state->lastDigits ?? $locked->last_digits;
                    $locked->save();
                    Log::critical('Web-платёж: деньги приняты, но тариф без администратора не включается', ['invoice' => $locked->invoice_id, 'reason' => $hold]);

                    return $locked;
                }

                if ($wasClosed) {
                    Log::warning('Web-платёж: банк подтвердил оплату по уже закрытому счёту, тариф включается', ['invoice' => $locked->invoice_id, 'was' => $locked->status]);
                }

                unset($payload['anomaly']);
                $locked->payload = $payload;

                $locked->fill([
                    'status' => Payment::STATUS_PAID,
                    'paid_at' => now(),
                    'rrn' => $state->rrn ?? $locked->rrn,
                    'last_digits' => $state->lastDigits ?? $locked->last_digits,
                ])->save();

                $activated = $this->activate($locked);

                return $locked;
            }

            if ($state->isDead() && $locked->bankReportedPaid()) {
                // Банк сам присылал «оплачено», а теперь отвечает «отменён / ошибка / просрочен»: деньги могли списаться.
                // Молча не закрываем, разбирается человек.
                $payload['anomaly'] = "банк присылал оповещение «оплачено», а на запрос состояния отвечает {$state->state}";
                $locked->payload = $payload;
                $locked->status = Payment::STATUS_VERIFYING;
                Log::critical('Web-платёж: банк сообщал об оплате, а теперь не подтверждает', ['invoice' => $locked->invoice_id, 'state' => $state->state]);
            } elseif ($state->isDead()) {
                $locked->status = match ($state->state) {
                    BankState::CANCELLED => Payment::STATUS_CANCELLED,
                    BankState::EXPIRED => Payment::STATUS_EXPIRED,
                    default => Payment::STATUS_FAILED,
                };
            } else {
                $this->expireIfStale($locked);
            }

            $locked->save();

            return $locked;
        });

        PaymentLog::event('bank.check', [
            'invoice' => $payment->invoice_id,
            'source' => $source,
            'found' => $state->found,
            'bank_state' => $state->state,
            'bank_sum' => $state->sumKopecks,
            'bank_message' => $state->message,
            'status_before' => $before,
            'status_after' => $payment->status,
            'plan_granted' => $activated !== null,
            'hold' => $payment->payload['hold'] ?? null,
            'anomaly' => $payment->payload['anomaly'] ?? null,
        ]);

        // Сообщение в Telegram — уже после фиксации в базе: сбой бота не должен откатывать оплату.
        if ($activated !== null) {
            $this->notifier->activated($activated);
        }

        return $payment;
    }

    /**
     * Фоновая сверка: спрашивает банк по открытым счетам, которые уже могли быть оплачены, и ещё несколько дней
     * перепроверяет закрытые без оплаты (не чаще раза в полчаса каждый). Сначала те, кого дольше не проверяли.
     *
     * @return int сколько счетов проверено
     */
    public function reconcileOpen(int $limit = 100): int
    {
        $payments = Payment::query()
            ->where('created_at', '<=', now()->subMinutes(2))
            ->where(fn ($query) => $query
                ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_VERIFYING])
                ->orWhere(fn ($closed) => $closed
                    ->whereIn('status', Payment::CLOSED_UNPAID_STATUSES)
                    ->where('created_at', '>=', now()->subDays(Payment::recheckDays()))
                    ->where(fn ($due) => $due
                        ->whereNull('checked_at')
                        ->orWhere('checked_at', '<=', now()->subMinutes(self::RECHECK_PAUSE_MINUTES)))))
            ->orderByRaw('checked_at is not null')
            ->orderBy('checked_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($payments as $payment) {
            try {
                $this->check($payment, 'cron');
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $payments->count();
    }

    /**
     * Почему оплаченный счёт нельзя включить без администратора; null, если можно. Это случаи, когда с момента
     * создания счёта обстоятельства изменились, и автоматическая выдача дала бы лишнее или пропала бы впустую.
     */
    private function holdReason(Payment $payment): ?string
    {
        if ($payment->is_test && ! config('webpayment.is_test')) {
            return 'это тестовый счёт, а приём платежей уже боевой: денег по нему не списывалось';
        }

        $user = $payment->botUser;

        if ($user === null) {
            return null;
        }

        if ($user->isRejected()) {
            return 'участница заблокирована: верните деньги или разблокируйте её и подтвердите оплату';
        }

        if ($user->currentPlan()->rank() > $payment->planEnum()->rank()) {
            return "у участницы уже действует пакет выше ({$user->currentPlan()->shortTitle()}), чем в этом счёте";
        }

        // Скидка при переходе: остаток, зачтённый в цену, должен быть ещё не использован.
        $credited = (array) ($payment->payload['upgrade']['subscriptions'] ?? []);

        if ($credited !== [] && $user->subscriptions()->whereIn('id', $credited)->where('ends_at', '>', now())->count() < count($credited)) {
            return 'счёт выставлен со скидкой, но зачтённый остаток прежнего пакета уже использован или закрыт';
        }

        return null;
    }

    /**
     * Включает тариф по оплаченному счёту и закрывает зачтённые периоды: и при подтверждении банком, и при ручном
     * подтверждении администратором. Возвращает подписку или null, если участницы уже нет (профиль удалён).
     */
    public function activate(Payment $payment, ?string $note = null): ?Subscription
    {
        $user = $payment->botUser;

        if ($user === null) {
            Log::critical('Web-платёж оплачен, но участницы больше нет: нужен возврат', ['invoice' => $payment->invoice_id, 'telegram_id' => $payment->telegram_id]);

            return null;
        }

        $subscription = $this->subscriptions->grant(
            $user,
            $payment->planEnum(),
            $payment->months,
            Subscription::SOURCE_PAYMENT,
            $payment,
            $note ?? 'Оплата '.$payment->invoice_id,
        );

        // Переход на тариф выше со скидкой за остаток: засчитанные периоды ниже стоящего тарифа закрываются
        $credited = (array) ($payment->payload['upgrade']['subscriptions'] ?? []);

        if ($credited !== []) {
            $this->subscriptions->spend($user, $credited);
        }

        return $subscription;
    }

    /** @return string|null описание расхождения или null, если всё сходится */
    private function mismatch(Payment $payment, BankState $state): ?string
    {
        if ($state->sumKopecks !== $payment->amount) {
            return "сумма: у нас {$payment->amount}, у банка ".var_export($state->sumKopecks, true);
        }

        if ($state->currency !== null && $state->currency !== $payment->currency) {
            return "валюта: у нас {$payment->currency}, у банка {$state->currency}";
        }

        if ($state->isTest !== null && $state->isTest !== $payment->is_test) {
            return 'признак теста не совпал: у нас '.($payment->is_test ? 'тест' : 'боевой').', у банка '.($state->isTest ? 'тест' : 'боевой');
        }

        if ($state->invoiceId !== null && $state->invoiceId !== $payment->invoice_id) {
            return "номер счёта: у нас {$payment->invoice_id}, у банка {$state->invoiceId}";
        }

        return null;
    }

    private function expireIfStale(Payment $payment): void
    {
        // По таймеру закрывается только счёт, по которому банк ничего не сообщал. «Проверяется» означает, что банк
        // присылал «оплачено»: такой счёт сам не истекает.
        if ($payment->status === Payment::STATUS_PENDING && $payment->expires_at->copy()->addMinutes(self::EXPIRY_GRACE_MINUTES)->isPast()) {
            $payment->status = Payment::STATUS_EXPIRED;
        }
    }

    /** @param array<string, mixed> $extra */
    private function remember(Payment $payment, array $extra): void
    {
        DB::transaction(function () use ($payment, $extra): void {
            $locked = Payment::query()->lockForUpdate()->findOrFail($payment->id);

            $locked->forceFill([
                'checked_at' => now(),
                'payload' => array_merge($locked->payload ?? [], $extra),
            ])->save();
        });
    }
}
