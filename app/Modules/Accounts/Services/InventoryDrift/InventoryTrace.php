<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

use Carbon\CarbonImmutable;

/**
 * One durable record that something happened to one account.
 *
 * `isChange` separates what may have changed the account (or its Starlink
 * line) from what only read it. `fields` names the columns the path may have
 * written: null when it may have written any, an empty list when it writes no
 * LEVANT column at all (an operation on the Starlink line). `writesRow` is
 * whether the path moves the row's `updated_at`, which is what lets it explain
 * one.
 *
 * `fields` says a column MAY have been written; `written` is the stronger
 * evidence some records keep — the value written (`to`) and the value it
 * replaced (`from`), per column — and only it can prove that a value standing
 * later is this write's. `act` names the one act several records describe (a
 * provider sync's run, its audit row, the plan it bound, the period it
 * recorded), keyed by an id those records themselves carry; null when the
 * record is an act of its own.
 */
final readonly class InventoryTrace
{
    /**
     * @param  list<string>|null  $fields
     * @param  array<string,mixed>  $extra  ids that let a reader find the record behind it
     * @param  array<string,array{from?:scalar|null,to?:scalar|null}>  $written
     */
    public function __construct(
        public string $source,
        public int $sourceId,
        public CarbonImmutable $at,
        public string $path,
        public string $action,
        public ?int $actorUserId,
        public bool $isHermes,
        public bool $isChange,
        public ?array $fields,
        public bool $writesRow,
        public array $extra = [],
        public ?string $anomaly = null,
        public ?string $act = null,
        public array $written = [],
    ) {}

    public function mayTouch(string $field): bool
    {
        return $this->fields === null || in_array($field, $this->fields, true);
    }

    /** The act this record belongs to: its own unless it names another. */
    public function actKey(): string
    {
        return $this->act ?? $this->source.':'.$this->sourceId;
    }

    /**
     * The same record, re-read: another path, a link to the act it is part
     * of, the worker's after all. Only what the arguments name changes.
     *
     * @param  array<string,mixed>  $extra  merged into the record's own
     */
    public function with(?string $path = null, ?bool $isHermes = null, ?string $act = null, array $extra = []): self
    {
        return new self(
            $this->source, $this->sourceId, $this->at, $path ?? $this->path, $this->action, $this->actorUserId,
            $isHermes ?? $this->isHermes, $this->isChange, $this->fields, $this->writesRow,
            $this->extra + $extra, $this->anomaly, $act ?? $this->act, $this->written,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'at' => $this->at->format('Y-m-d\TH:i:s\Z'),
            'path' => $this->path,
            'action' => $this->action,
            'actor_user_id' => $this->actorUserId,
            'is_hermes' => $this->isHermes,
            'source' => $this->source,
            'source_id' => $this->sourceId,
            'fields' => $this->fields,
        ] + $this->extra + ($this->anomaly === null ? [] : ['anomaly' => $this->anomaly]);
    }
}
