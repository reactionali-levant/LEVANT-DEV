<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Platform\Audit\AuditEvent;
use App\Platform\Tokens\Services\PairingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Aggregates already-logged data into admin-friendly counts.
 *
 * Sources:
 *   - code_request_logs   for code traffic, sources, top users/emails
 *   - audit_events        for pairing.* counts and recent failures
 *   - personal_access_tokens for active token counts
 *
 * No new logging is introduced — everything here is read-only.
 *
 * Authorization model: every endpoint reading this service is
 * admin-gated (auth + 2fa.verified + admin). Emails are returned in
 * plaintext so the operator can audit and follow up; verification
 * codes, tokens, and secrets remain off-limits — the AuditLogger
 * deny-list keeps those out of metadata, and this service avoids any
 * column that could carry one.
 */
class AnalyticsService
{
    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $now      = Carbon::now();
        $today    = $now->copy()->startOfDay();
        $weekAgo  = $now->copy()->subDays(7);
        $monthAgo = $now->copy()->subDays(30);

        return [
            'generated_at' => $now->toIso8601String(),

            'codes' => [
                'today'        => $this->codeCountSince($today),
                'last_7d'      => $this->codeCountSince($weekAgo),
                'last_30d'     => $this->codeCountSince($monthAgo),
                'success_30d'  => $this->codeCountSince($monthAgo, success: true),
                'failed_30d'   => $this->codeCountSince($monthAgo, success: false),
                // 7-day series for the dashboard mini chart (oldest → newest).
                'daily_7d'     => $this->dailySeries(7),
            ],

            'users_active_30d' => (int) \App\Models\User::query()
                ->whereNotNull('last_login_at')
                ->where('last_login_at', '>=', $monthAgo)
                ->count(),

            'sources_30d' => $this->sourceSplit($monthAgo),

            'top_users_30d'   => $this->topUsers($monthAgo),
            'top_emails_30d'  => $this->topEmails($monthAgo),

            'recent_failures' => $this->recentFailures(),
            // Per-row activity log for the admin "what happened" panel:
            // each entry pairs the human who asked with the mailbox they
            // asked for. Same masking + admin-only access as the rest.
            'recent_requests' => $this->recentRequests(),

            'pairing' => [
                'started_30d'   => $this->auditCountSince($monthAgo, 'pairing.started'),
                'completed_30d' => $this->auditCountSince($monthAgo, 'pairing.completed'),
                'failed_30d'    => $this->auditCountSince($monthAgo, 'pairing.failed'),
            ],

            'active_extension_tokens' => $this->activeExtensionTokenCount(),
        ];
    }

    /**
     * Per-day code-request totals for the last $days days, ordered oldest
     * first. Used by the dashboard mini chart. One small COUNT query per
     * day; cheap on the cardinality we actually have.
     *
     * @return array<int, array{date:string, count:int}>
     */
    private function dailySeries(int $days): array
    {
        $out = [];
        $end = Carbon::now()->endOfDay();
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = $end->copy()->subDays($i);
            $start = $d->copy()->startOfDay();
            $endOfDay = $d->copy()->endOfDay();
            $out[] = [
                'date'  => $start->toDateString(),
                'count' => (int) CodeRequestLog::where('created_at', '>=', $start)
                    ->where('created_at', '<=', $endOfDay)
                    ->count(),
            ];
        }
        return $out;
    }

    private function codeCountSince(Carbon $since, ?bool $success = null): int
    {
        $q = CodeRequestLog::query()->where('created_at', '>=', $since);
        if ($success !== null) {
            $q->where('success', $success);
        }
        return (int) $q->count();
    }

    /**
     * @return array<string, int>
     */
    private function sourceSplit(Carbon $since): array
    {
        $rows = CodeRequestLog::query()
            ->where('created_at', '>=', $since)
            ->select('source', DB::raw('count(*) as n'))
            ->groupBy('source')
            ->pluck('n', 'source')
            ->all();

        // Always include the well-known sources so the UI doesn't have to
        // special-case absence (zero is a valid analytic answer).
        foreach (['telegram', 'extension', 'api', 'web'] as $k) {
            $rows[$k] = (int) ($rows[$k] ?? 0);
        }
        return $rows;
    }

    /**
     * @return array<int, array{user_id:?int, name:?string, email:?string, count:int}>
     */
    private function topUsers(Carbon $since, int $limit = 10): array
    {
        $rows = CodeRequestLog::query()
            ->where('created_at', '>=', $since)
            ->whereNotNull('user_id')
            ->select('user_id', DB::raw('count(*) as n'))
            ->groupBy('user_id')
            ->orderByDesc('n')
            ->limit($limit)
            ->get();

        // Single follow-up to fetch user emails — avoids correlating in SQL
        // and keeps the query portable across MySQL / SQLite.
        $userMap = \App\Models\User::whereIn('id', $rows->pluck('user_id'))
            ->pluck('email', 'id')
            ->all();
        $nameMap = \App\Models\User::whereIn('id', $rows->pluck('user_id'))
            ->pluck('name', 'id')
            ->all();

        return $rows->map(fn ($r) => [
            'user_id' => $r->user_id,
            'name'    => $nameMap[$r->user_id] ?? null,
            'email'   => $userMap[$r->user_id] ?? null,
            'count'   => (int) $r->n,
        ])->all();
    }

    /**
     * @return array<int, array{email:string, count:int}>
     */
    private function topEmails(Carbon $since, int $limit = 10): array
    {
        $rows = CodeRequestLog::query()
            ->where('created_at', '>=', $since)
            ->select('email', DB::raw('count(*) as n'))
            ->groupBy('email')
            ->orderByDesc('n')
            ->limit($limit)
            ->get();

        return $rows->map(fn ($r) => [
            'email' => (string) $r->email,
            'count' => (int) $r->n,
        ])->all();
    }

    /**
     * @return array<int, array{occurred_at:?string, status:string, source:string, email:string, user_id:?int}>
     */
    private function recentFailures(int $limit = 10): array
    {
        return CodeRequestLog::query()
            ->where('success', false)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (CodeRequestLog $r) => [
                'occurred_at' => $r->created_at?->toIso8601String(),
                'status'      => (string) $r->status,
                'source'      => (string) $r->source,
                'email'       => (string) $r->email,
                'user_id'     => $r->user_id,
            ])
            ->values()
            ->all();
    }

    /**
     * Last $limit code requests (success or failure) joined with the
     * requesting user's name. Drives the admin "Recent Requests" panel:
     * answers "this mailbox was requested by this person, when, from
     * where, with what outcome".
     *
     * Joins are done in PHP rather than SQL so the model query stays
     * portable across MySQL / SQLite (tests use SQLite).
     *
     * @return array<int, array{
     *     occurred_at:?string,
     *     user_id:?int,
     *     user_name:?string,
     *     user_email:?string,
     *     email:string,
     *     status:string,
     *     source:string,
     *     success:bool,
     * }>
     */
    private function recentRequests(int $limit = 20): array
    {
        $rows = CodeRequestLog::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $userIds = $rows->pluck('user_id')->filter()->unique()->all();
        $userMap = \App\Models\User::whereIn('id', $userIds)
            ->get(['id', 'name', 'email'])
            ->keyBy('id');

        return $rows->map(function (CodeRequestLog $r) use ($userMap) {
            $u = $r->user_id ? ($userMap[$r->user_id] ?? null) : null;
            return [
                'occurred_at' => $r->created_at?->toIso8601String(),
                'user_id'     => $r->user_id,
                'user_name'   => $u?->name,
                'user_email'  => $u?->email,
                'email'       => (string) $r->email,
                'status'      => (string) $r->status,
                'source'      => (string) $r->source,
                'success'     => (bool) $r->success,
            ];
        })->values()->all();
    }

    private function auditCountSince(Carbon $since, string $action): int
    {
        return (int) AuditEvent::where('action', $action)
            ->where('occurred_at', '>=', $since)
            ->count();
    }

    private function activeExtensionTokenCount(): int
    {
        return (int) PersonalAccessToken::query()
            ->whereJsonContains('abilities', PairingService::TOKEN_ABILITY)
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->count();
    }

    /**
     * Kept around as a helper in case a future non-admin surface needs
     * to display masked emails. Not used by this service anymore — the
     * admin endpoints return plaintext.
     *
     *   alice@example.test  →  a***e@example.test
     *   x@y.test            →  x@y.test
     */
    public static function maskEmail(?string $email): ?string
    {
        if (!is_string($email) || $email === '') {
            return null;
        }
        $at = strrpos($email, '@');
        if ($at === false || $at < 1) {
            return mb_substr($email, 0, 1) . str_repeat('*', max(0, mb_strlen($email) - 1));
        }
        $local  = mb_substr($email, 0, $at);
        $domain = mb_substr($email, $at);   // includes @
        $len    = mb_strlen($local);
        if ($len <= 2) {
            return $local . $domain;
        }
        return mb_substr($local, 0, 1)
            . str_repeat('*', $len - 2)
            . mb_substr($local, -1)
            . $domain;
    }
}
