<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Announcements;

/**
 * An audience as it resolved at one moment: who will be sent a message, once
 * each, and who is in it but cannot be reached.
 */
final readonly class ResolvedAnnouncementAudience
{
    /**
     * @param  list<array{type:string,id:int,chat:string}>  $reachable
     * @param  list<array{type:string,id:int,chat:null}>  $skipped
     */
    public function __construct(
        public array $reachable,
        public array $skipped,
    ) {}

    /**
     * Counts only — the preview an administrator sees before sending carries
     * no name, no chat and no account.
     *
     * @return array{total:int, by_type:array<string,int>, skipped:int}
     */
    public function summary(): array
    {
        $byType = [];
        foreach ($this->reachable as $recipient) {
            $byType[$recipient['type']] = ($byType[$recipient['type']] ?? 0) + 1;
        }
        ksort($byType);

        return [
            'total' => count($this->reachable),
            'by_type' => $byType,
            'skipped' => count($this->skipped),
        ];
    }

    public function isEmpty(): bool
    {
        return $this->reachable === [] && $this->skipped === [];
    }
}
