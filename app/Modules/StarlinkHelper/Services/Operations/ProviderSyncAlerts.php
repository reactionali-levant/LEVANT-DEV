<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Operations;

use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncResult;
use App\Modules\StarlinkHelper\Services\Telegram\OpsReportTelegramClient;
use Illuminate\Support\Facades\Log;

/**
 * A short notice, in the operations chat, that a sync found something a person
 * has to reconcile — `PROVIDER_SYNC_ALERTS`, off by default.
 *
 * Sent after the sync has committed and never able to affect it: the client
 * never throws, and a failed delivery is a log line. A replay sends nothing,
 * so a retried request cannot post the same finding twice.
 *
 * What it carries is deliberately thin: the number the company login named,
 * what kind of finding it is, and whether it was a shadow evaluation. Never a
 * field value, an identifier, the other account's number, or a
 * classification, entity or place name — the chat is on Telegram, and the case
 * row holds everything an administrator needs.
 */
final readonly class ProviderSyncAlerts
{
    /** Stable labels; the codes never reach the chat. */
    private const LABELS = [
        ProviderSyncOutcome::NUMBER_MISMATCH => 'الجهاز مسجّل في LEVANT تحت رقم آخر، والرقم غير موجود',
        ProviderSyncOutcome::NUMBER_COLLISION => 'الجهاز مسجّل على حساب LEVANT آخر',
        ProviderSyncOutcome::DEVICE_IDENTITY_CONFLICT => 'معرّفات الجهاز تشير إلى أكثر من حساب',
        ProviderSyncOutcome::IDENTIFIER_CONFLICT => 'معرّف من Starlink مسجّل على حساب آخر',
        ProviderSyncOutcome::DEVICE_TYPE_CONFLICT => 'نوع الجهاز في Starlink يخالف LEVANT',
        ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH => 'Starlink يُظهر جهازاً مختلفاً عن المسجّل في LEVANT',
        ProviderSyncOutcome::ACCOUNT_NOT_FOUND => 'الحساب غير موجود في LEVANT',
        ProviderSyncOutcome::ALIAS_AMBIGUOUS => 'أكثر من بريد شركة بأرقام مختلفة',
    ];

    public function __construct(private OpsReportTelegramClient $telegram) {}

    public function isEnabled(): bool
    {
        return (bool) config('starlink_helper.provider_sync.alerts', false);
    }

    public function notify(ProviderSyncResult $result): void
    {
        // Null on a replay — `fromStored()` restores what the caller was
        // told, not what was recorded — so a retried request announces nothing
        // the first run did not.
        $outcome = (string) $result->recordedOutcome;
        if (! $this->isEnabled() || ! isset(self::LABELS[$outcome])) {
            return;
        }

        $lines = [
            '⚠️ مزامنة LEVANT — حالة تحتاج مراجعة',
            'الرقم حسب بريد الشركة: '.($result->providerAccountNumber ?? '—'),
            'النتيجة: '.self::LABELS[$outcome],
            'لم يتم تعديل أي بيانات.',
        ];
        if ($result->mode === ProviderSyncMode::SHADOW) {
            $lines[] = '(وضع تجريبي)';
        }

        $sent = $this->telegram->send(implode("\n", $lines));
        if (! $sent['ok']) {
            Log::warning('provider_sync.alert_failed', ['code' => $sent['code'], 'outcome' => $outcome]);
        }
    }
}
