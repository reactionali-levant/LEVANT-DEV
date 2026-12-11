<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * One serial in, one typed answer out — the result of the Activation V2
 * decision table (`ActivationSerialResolver`).
 *
 * The shape is deliberately asymmetric about what it carries:
 *
 *  - a usable outcome carries the account to bind;
 *  - a status refusal carries the status and the account's internal notes.
 *    The status is the requester's to know — it is why their own device
 *    cannot proceed. The notes are NOT: they are internal and never reach a
 *    requester (WORKFLOWS § 9), so every requester surface reads this answer
 *    through `forRequester()`, and only the approver's surfaces read `notes`.
 *    This said the requester was entitled to both, and the web filing, the
 *    package commit and the bot's reply all sent the notes to the requester;
 *  - a foreign refusal carries **nothing** — not the status, not the notes,
 *    not the account — because a serial naming another Entity's device must
 *    not confirm anything about it.
 */
final readonly class SerialResolution
{
    /** Case C: an unknown serial bound fresh stock from the global pool. */
    public const NEW_STOCK = 'new_stock';

    /** Case A: the serial's own account, ready to be activated directly. */
    public const EXISTING_ACCOUNT = 'existing_account';

    /** Case B: the device exists but its status forbids activation now. */
    public const REFUSED_STATUS = 'refused_status';

    /** The serial names another hierarchy's device. */
    public const REFUSED_FOREIGN = 'refused_foreign_hierarchy';

    /** More than one account carries this serial — a data-integrity stop. */
    public const REFUSED_DUPLICATE = 'refused_duplicate_serial';

    /** An activation for this serial or account is already running. */
    public const REFUSED_IN_FLIGHT = 'refused_active_job';

    /** No `جاهز للتفعيل` account of the requested device type exists. */
    public const NO_STOCK = 'no_stock';

    private function __construct(
        public string $outcome,
        public ?StarlinkAccount $account = null,
        public ?string $serviceStatus = null,
        public ?string $notes = null,
    ) {}

    public static function newStock(StarlinkAccount $account): self
    {
        return new self(self::NEW_STOCK, $account);
    }

    public static function existingAccount(StarlinkAccount $account): self
    {
        return new self(self::EXISTING_ACCOUNT, $account);
    }

    public static function refusedStatus(?string $serviceStatus, ?string $notes): self
    {
        return new self(self::REFUSED_STATUS, serviceStatus: $serviceStatus, notes: $notes);
    }

    public static function refusedForeign(): self
    {
        return new self(self::REFUSED_FOREIGN);
    }

    public static function refusedDuplicate(): self
    {
        return new self(self::REFUSED_DUPLICATE);
    }

    public static function refusedInFlight(): self
    {
        return new self(self::REFUSED_IN_FLIGHT);
    }

    public static function noStock(): self
    {
        return new self(self::NO_STOCK);
    }

    /**
     * What a REQUESTER may be told about this answer: the device's status,
     * never the account's internal notes.
     *
     * The one projection the requester's surfaces use — the web filing, the
     * web and bot package commit, the bot's filing reply — so none of them can
     * pick `notes` up by reading the object, and a new one has nothing to add.
     *
     * @return array{service_status: ?string}
     */
    public function forRequester(): array
    {
        return ['service_status' => $this->serviceStatus];
    }

    /** May an activation job be created from this answer? */
    public function isUsable(): bool
    {
        return $this->account !== null;
    }
}
