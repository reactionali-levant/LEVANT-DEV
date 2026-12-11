<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\ValueObjects\SerialNumber;
use InvalidArgumentException;

/**
 * Pure validation/normalisation of the /جديد fields. Throws
 * InvalidArgumentException whose message is the message-catalog key, so the
 * bot service can map a failure straight to the right Arabic reply.
 */
final class IntakeValidator
{
    /**
     * The canonical length of `intake_submissions.note`.
     *
     * Not a bot preference — it is what every other writer of that column
     * validates against, so it lives here as one number the Telegram surface
     * shares with them rather than a second one that can drift.
     */
    public const NOTE_LIMIT = 2000;

    /** @param array<string,string> $config */
    public function __construct(private readonly array $config) {}

    /**
     * Activation identity is the Serial Number, and nothing else.
     *
     * V2 removed the UT branch that used to sit first here: a UT names a
     * terminal, not the account identity the workflow keys on, and accepting
     * two identifier kinds meant every later layer had to branch on which one
     * it got. The account-scoped flows resolve any stored identifier through
     * `DeviceIdentifierStep` → `AccountIdentifierResolver` — a different
     * question (find an EXISTING account) with a different answer, and this
     * method is deliberately not part of it.
     *
     * The grammar itself lives in `SerialNumber`, the same value object the
     * approval resolver and Smart Import normalise through, so the wizard
     * cannot accept a serial the resolver would refuse.
     *
     * @return array{type:string,value:string,device_type:string}
     */
    public function validateIdentifier(string $raw): array
    {
        $serial = SerialNumber::tryFrom($raw);
        if ($serial === null) {
            throw new InvalidArgumentException('invalid_identifier');
        }

        // The grammar and exact-family mapping are both enforced by the value
        // object. Unknown M prefixes never reach this mapping.
        return ['type' => 'serial', 'value' => $serial->value, 'device_type' => $serial->deviceType()->value];
    }

    public function validateName(string $raw): string
    {
        $value = trim($raw);
        if ($value === '' || ! preg_match($this->config['name_regex'], $value)) {
            throw new InvalidArgumentException('invalid_name');
        }

        return $value;
    }

    public function validateEntity(string $raw): string
    {
        return $this->validateShortUnicodeText($raw, 120, 'invalid_entity');
    }

    /** Legacy compatibility alias. */
    public function validateCustomerParty(string $raw): string
    {
        try {
            return $this->validateEntity($raw);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('invalid_customer_party');
        }
    }

    public function validateDistributionPlace(string $raw): string
    {
        return $this->validateShortUnicodeText($raw, 160, 'invalid_distribution_place');
    }

    private function validateShortUnicodeText(string $raw, int $max, string $error): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $raw));
        if ($value === '' || mb_strlen($value) > $max) {
            throw new InvalidArgumentException($error);
        }

        return $value;
    }

    /**
     * Why somebody is asking for a device to be stopped.
     *
     * Same shape as `validateProblem()` and deliberately a separate method: the
     * two are the same rule today and mean different things, and sharing one
     * would make a later change to the fault limit silently change this one.
     *
     * Trimmed, non-empty after trimming — a message of spaces is not a reason —
     * and bounded by the same limit the fault description already uses, which
     * is the safe maximum this application has settled on.
     */
    public function validateStopReason(string $raw): string
    {
        $value = trim($raw);
        if ($value === '' || mb_strlen($value) > 1000) {
            throw new InvalidArgumentException('invalid_stop_reason');
        }

        return $value;
    }

    public function validateProblem(string $raw): string
    {
        $value = trim($raw);
        if ($value === '' || mb_strlen($value) > 1000) {
            throw new InvalidArgumentException('invalid_problem');
        }

        return $value;
    }

    /**
     * The optional note a requester may attach.
     *
     * 2000 characters, matching what `intake_submissions.note` is validated at
     * on every other surface (`UpdateIntakeSubmissionRequest`,
     * `SenderWorkspaceController`, `RequestCenterController`). One field, one
     * limit: a bot that accepted more would write a row the web forms then
     * refuse to save.
     *
     * Refused rather than cut. A note is the requester's own words, and silently
     * dropping the end of a sentence is worse than telling them it is too long —
     * they cannot see what was lost, and the operator reads something the
     * requester never wrote.
     */
    public function validateNote(string $raw): string
    {
        $value = trim($raw);
        if (mb_strlen($value) > self::NOTE_LIMIT) {
            throw new InvalidArgumentException('invalid_note');
        }

        return $value;
    }

    public function normalizeType(string $raw): string
    {
        $value = mb_strtolower(trim($raw));

        return match ($value) {
            'mini', 'ميني' => 'mini',
            'standard', 'ستاندارد', 'ستاندرد' => 'standard',
            default => throw new InvalidArgumentException('invalid_type'),
        };
    }
}
