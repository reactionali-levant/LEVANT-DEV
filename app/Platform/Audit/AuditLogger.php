<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes audit rows. Wraps insertion in try/catch so a logging failure
 * never blocks a user-facing request.
 *
 * Metadata is sanitized via a deny-list — any key matching /token|secret|
 * password|code/i is redacted before persistence. Defence-in-depth: even
 * if a caller leaks something, it does not reach disk.
 */
class AuditLogger
{
    private const SENSITIVE_KEY = '/(?:token|secret|password|^code$|api_key)/i';

    public function __construct(private readonly Request $request) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $module,
        string $action,
        string $result,
        ?User $actor = null,
        ?string $targetType = null,
        ?string $targetId = null,
        array $metadata = [],
    ): void {
        try {
            AuditEvent::create([
                'occurred_at'      => now(),
                'actor_user_id'    => $actor?->getKey(),
                'actor_session_id' => $this->shortSessionId(),
                'actor_ip'         => $this->request->ip(),
                'actor_user_agent' => mb_substr((string) $this->request->userAgent(), 0, 255),
                'module'           => $module,
                'action'           => $action,
                'result'           => $result,
                'target_type'      => $targetType,
                'target_id'        => $targetId === null ? null : mb_substr($targetId, 0, 120),
                'metadata'         => $this->sanitize($metadata) ?: null,
            ]);
        } catch (Throwable $e) {
            // Never throw from the audit path — fall back to file log so the
            // event is still preserved somewhere.
            Log::error('audit.write_failed', [
                'module' => $module,
                'action' => $action,
                'reason' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Convenience for the very common "success" case.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function success(string $module, string $action, ?User $actor = null, array $metadata = []): void
    {
        $this->record($module, $action, AuditEvent::RESULT_SUCCESS, $actor, null, null, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function denied(string $module, string $action, ?User $actor = null, array $metadata = []): void
    {
        $this->record($module, $action, AuditEvent::RESULT_DENIED, $actor, null, null, $metadata);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function error(string $module, string $action, ?User $actor = null, array $metadata = []): void
    {
        $this->record($module, $action, AuditEvent::RESULT_ERROR, $actor, null, null, $metadata);
    }

    /**
     * Hash + truncate the session id so we can correlate events without
     * storing the raw cookie.
     */
    private function shortSessionId(): ?string
    {
        try {
            $id = $this->request->hasSession() ? $this->request->session()->getId() : null;
        } catch (Throwable) {
            return null;
        }
        return $id ? substr(hash('sha256', $id), 0, 32) : null;
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function sanitize(array $data): array
    {
        $clean = [];
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SENSITIVE_KEY, $k)) {
                $clean[$k] = '[redacted]';
                continue;
            }
            $clean[$k] = is_array($v) ? $this->sanitize($v) : $v;
        }
        return $clean;
    }
}
