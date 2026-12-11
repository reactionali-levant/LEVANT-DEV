<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * Which of LEVANT's plans a Starlink product IS — and how LEVANT knows it.
 *
 * Two answers that were once one. `ProviderPlanValue` names a product by an id
 * somebody has seen on a real account, else by Starlink's own description
 * words («التجوال - غير محدود», "Roam - 100 GB"). Both are good enough to SHOW
 * a plan and to keep LEVANT's 65 / 130 in step with a sync. Only the first is
 * good enough to WRITE to a customer's line: a description is localised free
 * text, and a new catalogue's product that happens to read like Roam Unlimited
 * is not proven to be the plan LEVANT sells (owner, 2026-10-04).
 *
 *     known_product_id  an id in ProviderPlanValue's map, exactly as captured
 *                       — recognised AND trusted for a provider write
 *     description       recognised, but not from an id exactly as captured:
 *                       Starlink's words, or an id that matches a known one
 *                       only once normalised — shown, compared, synced;
 *                       never written to
 *     unknown           not one of LEVANT's plans (Residential, Standby, a
 *                       fee, anything unread) — `package` null
 *
 * A new catalogue therefore arrives safely: LEVANT reads it from the words, no
 * write is offered, one read-only capture confirms the id, the id is added to
 * the server's map, and the write becomes eligible — no extension release.
 *
 * The named constructors are the only way in, so `description` and
 * `known_product_id` always carry a plan and `unknown` never does.
 */
final readonly class ProviderPlanClassification
{
    public const SOURCE_KNOWN_PRODUCT_ID = 'known_product_id';

    public const SOURCE_DESCRIPTION = 'description';

    public const SOURCE_UNKNOWN = 'unknown';

    public const SOURCES = [self::SOURCE_KNOWN_PRODUCT_ID, self::SOURCE_DESCRIPTION, self::SOURCE_UNKNOWN];

    /** @param ?string $amount LEVANT's amount (`ProviderPlanValue::UNLIMITED` / `ONE_HUNDRED_GB`), or null */
    private function __construct(public ?string $amount, public string $source) {}

    public static function knownProductId(string $amount): self
    {
        return new self($amount, self::SOURCE_KNOWN_PRODUCT_ID);
    }

    public static function description(string $amount): self
    {
        return new self($amount, self::SOURCE_DESCRIPTION);
    }

    public static function unknown(): self
    {
        return new self(null, self::SOURCE_UNKNOWN);
    }

    /** `100gb` / `unlimited`, or null for a product LEVANT does not sell. */
    public function package(): ?string
    {
        return ProviderPlanValue::packageFor($this->amount);
    }

    /** Named as one of LEVANT's plans, by either source — enough to show and compare. */
    public function isRecognized(): bool
    {
        return $this->amount !== null;
    }

    /** Named by an id the server has seen — the only basis for a provider write. */
    public function isTrustedForProviderWrite(): bool
    {
        return $this->source === self::SOURCE_KNOWN_PRODUCT_ID;
    }

    /** @return array{package: ?string, source: string} */
    public function toArray(): array
    {
        return ['package' => $this->package(), 'source' => $this->source];
    }
}
