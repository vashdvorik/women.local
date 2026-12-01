<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Журнал платежей: отдельный файл `storage/logs/payments-ГГГГ-ММ-ДД.log`, хранится 90 дней, пишется всегда (уровень
 * журнала сайта на него не влияет). Сюда попадает каждое событие денежного пути: счёт создан, банк прислал оповещение,
 * счёт проверен в банке (что спросили, что ответил, что стало), тариф включён, администратор проверил или подтвердил.
 * По нему можно восстановить, что именно произошло со счётом и когда.
 *
 * Секретов здесь нет: ни пароля торговца, ни подписей, ни данных карты. Сбой записи платёж не ломает.
 */
final class PaymentLog
{
    /** @param array<string, mixed> $context */
    public static function event(string $event, array $context = []): void
    {
        try {
            Log::channel('payments')->info($event, $context);
        } catch (Throwable) {
            // Журнал вспомогательный: из-за него деньги не должны терять путь.
        }
    }
}
