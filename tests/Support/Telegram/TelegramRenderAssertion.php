<?php

declare(strict_types=1);

namespace Tests\Support\Telegram;

use PHPUnit\Framework\Assert;

/**
 * The count half of `assertRendered()`.
 *
 * Exists so the migrated assertions could keep the shape they already had —
 * `…->once()`, `…->twice()` — because a count that quietly became "at least
 * one" during a mechanical migration is exactly the kind of weakened check that
 * passes whether or not the code works.
 */
final readonly class TelegramRenderAssertion
{
    /** @param list<RenderedTelegramMessage> $matches */
    public function __construct(private array $matches, private string $context) {}

    public function once(): self
    {
        return $this->times(1);
    }

    public function twice(): self
    {
        return $this->times(2);
    }

    public function times(int $expected): self
    {
        Assert::assertCount(
            $expected,
            $this->matches,
            "expected {$expected} matching message(s) the sender saw. Rendered: {$this->context}",
        );

        return $this;
    }

    public function atLeastOnce(): self
    {
        Assert::assertGreaterThanOrEqual(1, count($this->matches), "Rendered: {$this->context}");

        return $this;
    }

    /** The matched messages, for a test that needs to look inside one. */
    public function messages(): array
    {
        return $this->matches;
    }

    public function first(): RenderedTelegramMessage
    {
        return $this->matches[0];
    }
}
