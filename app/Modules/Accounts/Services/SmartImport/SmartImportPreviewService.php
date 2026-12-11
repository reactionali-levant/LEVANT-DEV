<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport;

use App\Models\User;
use App\Modules\Accounts\Exceptions\WorkbookStructureException;
use App\Modules\Accounts\Models\AccountImportBatch;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\ServiceStatusTransitionService;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookRowLimitExceeded;
use App\Modules\Accounts\Services\SmartImport\Workbook\WorkbookRowReader;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Platform\Audit\AuditLogger;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Builds a server-owned preview of what an import would do.
 *
 * ## One preview, four containers
 *
 * `.csv`, `.txt`, `.xlsx` and `.xlsm` all arrive here and all leave as the same
 * normalised rows — `SmartImportRowStream` picks the reader and nothing below it
 * knows which. There is no second importer, no second planner and no second
 * Preview/Apply contract; a workbook is an input format, not a product.
 *
 * ## Read-only, and that is the whole contract
 *
 * A preview creates no Classification, no Entity, no Distribution Place, no
 * assignment and no account. The only things it writes are its own bookkeeping:
 * the batch row that owns it, the stored upload, the row-level artifact, and one
 * audit event. A test asserts exactly that, because "preview" is a promise the
 * apply step is allowed to rely on.
 *
 * ## Where the data lives, and why not in one column
 *
 * A 10,000-row file cannot have its rows put in `summary` JSON. That column
 * would become megabytes, get loaded on every batch read, and turn a listing
 * page into a memory problem. So:
 *
 *  - `summary` holds aggregate counts, the deduplicated hierarchy plan, and
 *    grouped reason counts — small, and safe to read anywhere.
 *  - row-level results go to a private JSONL artifact, one row per line, read
 *    back a page at a time and never loaded whole.
 *  - the **original uploaded file stays the source of truth**. At apply time it
 *    is re-read and re-hashed; the artifact is a convenience for showing the
 *    operator what to expect, never an authority.
 *
 * The artifact path is derived from the batch reference by the storage service.
 * A client never sees it, never chooses it, and cannot reach it — it is on a
 * private disk, and ownership is checked through the batch row.
 */
final class SmartImportPreviewService
{
    private const DISK = 'account_imports';

    public const ERR_MODE = 'invalid_import_mode';

    public const ERR_FILE = 'invalid_import_file';

    public const ERR_DENIED = 'permission_denied';

    public const ERR_EMPTY = 'empty_file';

    public const ERR_TOO_MANY_ROWS = 'row_limit_exceeded';

    /** Two rows for one account that do not agree about what the account is. */
    public const BLOCKED_CONFLICTING_DUPLICATE = 'conflicting_duplicate_account_number';

    /** A secondary identifier in this row already belongs to a different account. */
    public const BLOCKED_IDENTIFIER_CONFLICT = 'account_identifier_conflict';

    /** Rows dropped because an earlier row said exactly the same thing. */
    public const WARN_DUPLICATE_MERGED = 'duplicate_rows_merged';

    /** The file named notes and this actor may not write them. */
    public const WITHHELD_NOTES = 'notes_permission_missing';

    /** The file named a financial column and this actor may not write them. */
    public const WITHHELD_SENSITIVE = 'sensitive_permission_missing';

    /** @var list<string> Containers this importer reads. */
    public const ACCEPTED_EXTENSIONS = ['csv', 'txt', 'xlsx', 'xlsm'];

    public function __construct(
        private readonly SmartImportRowStream $stream,
        private readonly HierarchyResolutionService $hierarchy,
        private readonly PlatformPermissionService $permissions,
        private readonly UserAssignmentService $assignments,
        private readonly SmartImportArtifact $artifact,
        private readonly AuditLogger $audit,
        private readonly ServiceStatusTransitionService $serviceStatus,
        private readonly AccountScopeResolver $scopes,
    ) {}

    /**
     * Analyses an upload and persists a preview nobody has applied yet.
     *
     * @return array{batch:AccountImportBatch,scope:SmartImportScope}
     */
    public function create(User $actor, UploadedFile $file, string $mode): array
    {
        // Re-read the actor rather than trusting the session copy, then resolve
        // scope once. Everything below reads that object, so the preview cannot
        // describe authority the apply step would not honour.
        $canonical = User::query()->find($actor->getKey());
        if ($canonical === null) {
            throw new InvalidArgumentException(self::ERR_DENIED);
        }

        $scope = SmartImportScope::for($canonical, $this->permissions, $this->assignments);
        if (! $scope->canPreview) {
            throw $this->rejected($canonical, self::ERR_DENIED);
        }

        if (! in_array($mode, AccountImportBatch::MODES, true)) {
            throw $this->rejected($canonical, self::ERR_MODE);
        }

        // Each mode needs its own key. Checked after the mode is known to be
        // real, so an unrecognised value is reported as a bad mode rather than
        // as a permission failure — the caller gets the reason that is true.
        if (! $scope->allowsMode($mode)) {
            throw $this->rejected($canonical, self::ERR_DENIED);
        }

        try {
            $extension = $this->assertAcceptableFile($file);
        } catch (InvalidArgumentException $e) {
            throw $this->rejected($canonical, $e->getMessage());
        }

        // The stored key is generated here, and keeps the uploaded extension
        // because that is how the apply knows which reader to use. The original
        // filename is kept only as a display label, sanitised, and is never part
        // of a path — an uploaded name is attacker-controlled and has no
        // business steering the filesystem.
        $reference = bin2hex(random_bytes(20));
        $key = 'previews/'.$reference.'.'.$extension;
        $label = mb_substr(
            (string) preg_replace('/[^\pL\pN._ -]+/u', '_', basename($file->getClientOriginalName())),
            0, 190,
        );

        $stream = fopen((string) $file->getRealPath(), 'rb');
        if ($stream === false || ! Storage::disk(self::DISK)->put($key, $stream)) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new RuntimeException('import_storage_failed');
        }
        fclose($stream);

        try {
            $path = Storage::disk(self::DISK)->path($key);
            $hash = (string) hash_file('sha256', $path);

            try {
                $plan = $this->analyse($path, $scope, $mode, $reference, $canonical);
            } catch (WorkbookRowLimitExceeded) {
                // Reported as this service's own refusal, so the operator is
                // told the same thing whichever container the rows arrived in.
                throw new InvalidArgumentException(self::ERR_TOO_MANY_ROWS);
            }
            if ($plan['summary']['rows'] === 0) {
                throw new InvalidArgumentException(self::ERR_EMPTY);
            }

            $batch = new AccountImportBatch;
            $batch->forceFill([
                'reference' => $reference,
                'mode' => $mode,
                'storage_key' => $key,
                'file_hash' => $hash,
                'original_filename' => $label,
                'actor_user_id' => $canonical->getKey(),
                'status' => 'pending',
                // Compact by construction: counts and the deduplicated plan.
                // Never the rows.
                'summary' => $plan['summary'],
                'expires_at' => now()->addMinutes((int) config('accounts.smart_import.preview_ttl_minutes')),
            ])->save();

            $this->audit->success('accounts', 'smart_import.preview_created', $canonical, [
                'batch_id' => (int) $batch->getKey(),
                'batch_reference' => $reference,
                'mode' => $mode,
                'format' => $extension,
                'rows' => $plan['summary']['rows'],
                'valid' => $plan['summary']['valid'],
                'blocked' => $plan['summary']['blocked'],
                'hierarchy_creations' => $plan['summary']['hierarchy_creations'],
            ]);

            return ['batch' => $batch, 'scope' => $scope];
        } catch (Throwable $e) {
            // Nothing half-written survives a failed preview.
            Storage::disk(self::DISK)->delete($key);
            $this->artifact->delete($reference);

            // A fixed code for a known rejection; a generic one otherwise. Never
            // the exception message — a parse failure quotes the data that caused
            // it, and that data is exactly what must not reach an audit row.
            $this->rejected(
                $canonical,
                $e instanceof InvalidArgumentException
                    ? $e->getMessage()
                    : (self::translateReaderFailure($e) ?? 'preview_analysis_failed'),
                $reference,
            );

            throw $e;
        }
    }

    /**
     * Records a refused preview and returns the exception to throw.
     *
     * `preview_failed` should mean "a preview was refused", not "a preview was
     * refused for one particular reason". Before this existed the event fired only
     * on a permission denial, so a rejected *file* — empty, past the row limit, an
     * oversized cell — left no trace at all, and an operator repeatedly pushing
     * malformed files was invisible in the audit trail.
     *
     * The reason is always one of this class's own constants. Return value rather
     * than a throw so the caller keeps `throw` at the site where it happens.
     */
    private function rejected(User $actor, string $code, ?string $reference = null): InvalidArgumentException
    {
        $metadata = ['reason' => $code];
        if ($reference !== null) {
            $metadata['batch_reference'] = $reference;
        }

        // `denied` is for an authorisation refusal; a malformed file is an error.
        // Keeping the result field meaningful is worth the branch.
        if ($code === self::ERR_DENIED) {
            $this->audit->denied('accounts', 'smart_import.preview_failed', $actor, $metadata);
        } else {
            $this->audit->error('accounts', 'smart_import.preview_failed', $actor, $metadata);
        }

        return new InvalidArgumentException($code);
    }

    /**
     * Walks the file in bounded chunks, resolving hierarchy and account effect.
     *
     * Takes a path, not an array. CSV rows are streamed a chunk at a time; a
     * workbook is parsed whole because PhpSpreadsheet gives no other option, and
     * even then only the normalised rows are held, never the sheet.
     *
     * @return array{summary:array<string,mixed>}
     */
    private function analyse(string $path, SmartImportScope $scope, string $mode, string $reference, User $actor): array
    {
        $chunkSize = max(1, (int) config('accounts.smart_import.chunk_size'));
        $maxRows = (int) config('accounts.smart_import.max_rows');

        // Its own pass, because two rows for one account can be a thousand rows
        // apart and the planner only ever holds one chunk.
        $duplicates = DuplicateRowIndex::build($this->stream->rows($path, $maxRows));

        $counts = [
            'rows' => 0, 'valid' => 0, 'unchanged' => 0,
            'blocked' => 0, 'warnings' => 0, 'hierarchy_creations' => 0,
            'create' => 0, 'update' => 0, 'deduplicated' => 0,
        ];
        $blockedBy = [];
        $warnedBy = [];
        $plan = new HierarchyPlan;

        $writer = $this->artifact->writer($reference);

        $block = function (int $line, string $reason, ?string $number) use (&$counts, &$blockedBy, $writer): void {
            $counts['blocked']++;
            // Counted per reason. A wall of a thousand identical sentences is
            // not a report; "مكان بدون جهة — 823" is.
            $blockedBy[$reason] = ($blockedBy[$reason] ?? 0) + 1;
            $writer->write(array_filter([
                'row' => $line,
                'status' => 'blocked',
                'reason' => $reason,
                'account_number' => $number,
            ], static fn ($value): bool => $value !== null));
        };

        try {
            foreach ($this->stream->chunks($path, $maxRows, $chunkSize) as $outcomes) {
                $chunk = [];

                foreach ($outcomes as $outcome) {
                    $row = $outcome['row'];

                    // Rows the reader itself refused — no account number, an
                    // identity it could not read, an unparseable date, a money
                    // cell that would have to be guessed at.
                    if ($row === null) {
                        $counts['rows']++;
                        $error = $outcome['error'];
                        $block(
                            (int) ($error['row'] ?? 0),
                            (string) ($error['code'] ?? HierarchyResolution::MALFORMED_ROW),
                            $error['account_number'] ?? null,
                        );

                        continue;
                    }

                    $number = (string) ($row['account_number'] ?? '');
                    $line = (int) ($row['row'] ?? 0);

                    switch ($duplicates->statusOf($number)) {
                        case DuplicateRowIndex::CONFLICTING:
                            // Every occurrence, not one of them: the file states
                            // two different things about this account and there
                            // is no rule that says which was meant.
                            $counts['rows']++;
                            $block($line, self::BLOCKED_CONFLICTING_DUPLICATE, $number);

                            continue 2;

                        case DuplicateRowIndex::IDENTICAL:
                            if (! $duplicates->isPlannedOccurrence($number, $line)) {
                                $counts['rows']++;
                                $counts['deduplicated']++;
                                $writer->write([
                                    'row' => $line,
                                    'status' => 'duplicate_merged',
                                    'account_number' => $number,
                                ]);

                                continue 2;
                            }
                            $warnedBy[self::WARN_DUPLICATE_MERGED] = ($warnedBy[self::WARN_DUPLICATE_MERGED] ?? 0) + 1;
                            break;
                    }

                    $chunk[] = $row;
                }

                if ($chunk === []) {
                    continue;
                }

                // One bulk fetch per level for the whole chunk, then in-memory
                // lookups. This is what keeps query count off the row count.
                $existing = $this->existingAccountsFor($chunk, $actor);
                $this->hierarchy->prime($chunk, $existing);
                $identifierOwners = $this->identifierOwnersFor($chunk);

                foreach ($chunk as $row) {
                    $counts['rows']++;
                    $number = (string) ($row['account_number'] ?? '');
                    $line = (int) ($row['row'] ?? 0);
                    $match = $existing[$number] ?? null;

                    $resolution = $this->hierarchy->resolve($row, $scope, $match);
                    if ($resolution->isBlocked()) {
                        $block($line, (string) $resolution->blockedReason, $number);

                        continue;
                    }

                    $effect = $this->accountEffect($row, $resolution, $match, $identifierOwners, $mode, $scope);
                    if ($effect['blocked'] !== null) {
                        $block($line, $effect['blocked'], $number);

                        continue;
                    }

                    if ($resolution->needsCreation()) {
                        $plan->add($resolution);
                        $counts['hierarchy_creations']++;
                    }

                    $counts['valid']++;
                    $counts[$effect['action']] = ($counts[$effect['action']] ?? 0) + 1;

                    $warnings = $resolution->warnings;
                    foreach ($warnings as $reason) {
                        $warnedBy[$reason] = ($warnedBy[$reason] ?? 0) + 1;
                    }
                    if ($warnings !== []) {
                        $counts['warnings']++;
                    }

                    // Counted per reason, so the summary can say how many rows
                    // will have columns withheld and why — before anything is
                    // written, which is the point of a preview.
                    foreach ($effect['withheld'] ?? [] as $reason) {
                        $counts['withheld'][$reason] = ($counts['withheld'][$reason] ?? 0) + 1;
                    }

                    // Why spare stock will not reach the queue, per reason. The
                    // operator sees this before applying, which is when it is
                    // still cheap to fix the file.
                    // V2: allocation blockers are gone with the queue; nothing to count.

                    $writer->write([
                        'row' => $line,
                        'account_number' => $number,
                        'status' => $resolution->needsCreation() ? 'needs_hierarchy' : 'ready',
                        'action' => $effect['action'],
                        'warnings' => $warnings,
                        'withheld' => $effect['withheld'] ?? [],
                        'proposes' => array_values(array_filter([
                            $resolution->proposedClassification,
                            $resolution->proposedEntity,
                            $resolution->proposedPlace,
                        ])),
                    ]);
                }
            }
        } finally {
            $writer->close();
        }

        return [
            'summary' => $counts + [
                'unique_accounts' => $duplicates->distinctAccounts(),
                'conflicting_accounts' => $duplicates->conflictingAccounts(),
                'hierarchy_plan' => $plan->toArray(),
                'blocked_by' => $blockedBy,
                'warned_by' => $warnedBy,
            ],
        ];
    }

    /**
     * Existing accounts referenced by this chunk, fetched in one query.
     *
     * Matching is `account_number` and nothing else. The other identifiers are
     * used as a *conflict guard* rather than as match keys — see accountEffect().
     *
     * @param  list<array<string,mixed>>  $chunk
     * @return array<string,StarlinkAccount>
     */
    /**
     * The accounts this chunk refers to — as far as THIS actor can see them.
     *
     * The lookup was unscoped, so a supervisor uploading a file of account
     * numbers learned which of them exist: a number in somebody else's branch
     * came back as `update: 1` while an unknown number came back as
     * `create: 1`. That is an enumeration oracle over the whole estate for
     * somebody with a grant on one classification, and it needs no apply step
     * and leaves no write behind.
     *
     * Scoping here makes an invisible account indistinguishable from an absent
     * one — both read as `create`. The apply step then refuses the row on its
     * own guard, so the preview under-promising is safe; the reverse, a preview
     * that confirms existence, is not recoverable once it has answered.
     */
    private function existingAccountsFor(array $chunk, User $actor): array
    {
        $numbers = array_values(array_filter(array_map(
            static fn (array $row): string => (string) ($row['account_number'] ?? ''),
            $chunk,
        )));
        if ($numbers === []) {
            return [];
        }

        return $this->scopes
            ->apply(StarlinkAccount::query(), $actor)
            ->whereIn('account_number', $numbers)
            // Every column the diff compares, or the comparison is wrong. A
            // column left out of this select reads as null on the model and so
            // looks changed for any row that supplies a value — which would make
            // `unchanged` unreachable and put the preview right back to promising
            // updates the apply will skip.
            ->get(array_merge(
                ['id', 'account_number', 'classification_id', 'entity_id', 'distribution_place_id'],
                // The allocation columns are compared too, and `allocation_status`
                // is also read by the plan itself to decide whether the account is
                // the workflow's rather than the import's.
                ['allocation_status', 'allocation_order', 'inventory_service_status', 'pending_classification_hash'],
                /*
                 * The two timestamps the queue reads, and neither is compared.
                 *
                 * `dequeueBlockers()` refuses to release an account that carries
                 * `reserved_at` or `activated_at` — a device something has
                 * already taken. Left out of this select they read as null on
                 * the model, so the preview found no blocker and promised an
                 * update the apply then refused. That is the precise
                 * preview/apply divergence this select exists to prevent, in a
                 * column nobody thought to add because the diff never looks at
                 * it.
                 */
                ['reserved_at', 'activated_at'],
                AccountRowDiff::IMPORTABLE,
            ))
            ->keyBy('account_number')
            ->all();
    }

    /**
     * Which account already owns each secondary identifier named in this chunk.
     *
     * A separate lookup from `existingAccountsFor()`, and separate on purpose.
     * The **match key is still `account_number` and only that** — this is a
     * *conflict guard*, which answers "does some other account already hold this
     * serial?", a different question from "which account is this row about".
     *
     * Without it a row claiming another account's serial would sail through,
     * because the other account is not in the chunk and so is not in
     * `existingAccountsFor()`.
     *
     * @param  list<array<string,mixed>>  $chunk
     * @return array<string,array<string,string>> identifier => value => owning account number
     */
    private function identifierOwnersFor(array $chunk): array
    {
        $wanted = ['serial_number' => [], 'kit_number' => [], 'ut_number' => [], 'acc_number' => []];
        foreach ($chunk as $row) {
            foreach (array_keys($wanted) as $identifier) {
                $value = $row[$identifier] ?? null;
                if ($value !== null && $value !== '') {
                    $wanted[$identifier][(string) $value] = true;
                }
            }
        }

        $wanted = array_filter($wanted);
        if ($wanted === []) {
            return [];
        }

        $owners = [];
        // One query for the whole chunk, all four identifiers at once.
        StarlinkAccount::query()
            ->where(function ($query) use ($wanted): void {
                foreach ($wanted as $identifier => $values) {
                    $query->orWhereIn($identifier, array_keys($values));
                }
            })
            ->get(['account_number', 'serial_number', 'kit_number', 'ut_number', 'acc_number'])
            ->each(function (StarlinkAccount $account) use (&$owners, $wanted): void {
                foreach (array_keys($wanted) as $identifier) {
                    $value = (string) ($account->{$identifier} ?? '');
                    if ($value !== '' && isset($wanted[$identifier][$value])) {
                        $owners[$identifier][$value] = (string) $account->account_number;
                    }
                }
            });

        return $owners;
    }

    /**
     * What this row would do to an account, and whether it may.
     *
     * @param  array<string,mixed>  $row
     * @param  array<string,array<string,string>>  $identifierOwners
     * @return array{action:string,blocked:?string}
     */
    private function accountEffect(
        array $row,
        HierarchyResolution $resolution,
        ?StarlinkAccount $match,
        array $identifierOwners,
        string $mode,
        SmartImportScope $scope,
    ): array {
        $number = (string) ($row['account_number'] ?? '');
        if ($number === '') {
            return ['action' => 'create', 'blocked' => HierarchyResolution::MALFORMED_ROW];
        }

        // If a secondary identifier in this row is already held by a DIFFERENT
        // account, the file is describing two accounts at once. Refuse rather
        // than pick one, and never merge them: no identifier is treated as
        // "stronger" than another, because no existing rule says one is. This is
        // the blocker that stops a serial being quietly moved off the account
        // that has it.
        foreach (['serial_number', 'kit_number', 'ut_number', 'acc_number'] as $identifier) {
            $value = $row[$identifier] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $owner = $identifierOwners[$identifier][(string) $value] ?? null;
            if ($owner !== null && $owner !== $number) {
                return ['action' => 'create', 'blocked' => self::BLOCKED_IDENTIFIER_CONFLICT];
            }
        }

        if ($match === null) {
            // `insert_only` is the mode that refuses to touch what exists; a new
            // row is fine in every mode.
            //
            // A new account is reported for allocation too. Most rows in a first
            // load are creates, so reporting only updates would leave the very
            // import the report was written for saying nothing.
            /*
             * A created row may claim `جاهز للتفعيل` only if the row itself
             * is pool-eligible — a serial in the same breath is the
             * contradiction the apply refuses, and the preview must say so
             * first. The probe is an unsaved model carrying the row's fields,
             * which is exactly the shape blockersFor() documents.
             */
            $fields = AccountRowDiff::fieldsFor($row, $resolution, $scope->canWriteNotes, $scope->canWriteSensitive);
            $transition = $this->serviceStatus->transitionTargetFor(null, $fields);
            if ($transition !== null) {
                $probe = new StarlinkAccount;
                $writable = $fields;
                unset($writable['service_status']);
                $probe->forceFill($writable);

                $blockers = $this->serviceStatus->blockersFor($probe, $transition);
                if ($blockers !== []) {
                    return ['action' => 'create', 'blocked' => $blockers[0], 'withheld' => []];
                }
            }

            return [
                'action' => 'create',
                'blocked' => null,
                'withheld' => $scope->withheldBy($row),
            ];
        }

        if ($mode === AccountImportBatch::MODE_INSERT_ONLY) {
            return ['action' => 'unchanged', 'blocked' => null];
        }

        // Whether this row would actually change anything, decided by the same
        // helper the apply uses. Reporting every matched row as an update was
        // technically defensible and practically a lie: the apply skips rows where
        // nothing differs, so the preview promised writes that never happened.
        $fields = AccountRowDiff::fieldsFor($row, $resolution, $scope->canWriteNotes, $scope->canWriteSensitive);

        // V2: no file column moves allocation machinery. The retired machine
        // column is dropped from the writable set exactly as the apply drops
        // it, so the two keep describing the same write.
        unset($fields['inventory_service_status']);

        // The same columns the apply will withhold, removed here too. Without
        // this the preview promises an update to an activated account and the
        // apply writes nothing — the preview-describes-the-apply rule broken in
        // the other direction from the allocation case above.
        $withheld = ActivationOwnedAccountFields::strip($fields, $match);

        /*
         * The service-status transition, asked read-only.
         *
         * Everything the domain will refuse at write time from THIS database
         * state is decidable now, and a preview that says "update" over a row
         * the apply will refuse is a button that describes one thing and does
         * another. The same two methods the apply uses decide it —
         * `transitionTargetFor()` for whether the row is the queue's business,
         * `blockersFor()` for whether it may proceed — so the two cannot
         * disagree about a row they both see.
         *
         * Asked of `$withheld['fields']` rather than of the raw row: an account
         * the workflow holds has already lost `service_status` above, and a
         * withheld column is not a transition. Staleness remains the apply's to
         * catch under its lock.
         */
        $transition = $this->serviceStatus->transitionTargetFor($match, $withheld['fields']);
        if ($transition !== null) {
            /*
             * Judged on the account as the row will leave it, not as it stands.
             *
             * The apply writes the ordinary columns first and transitions
             * afterwards, precisely so the blockers see the values the row
             * establishes. A preview that asked about the stored row would
             * report a missing device type on a row that supplies one — which
             * is a false refusal, and the parity test caught exactly that.
             *
             * `service_status` is left off the probe: the apply hands that
             * column to the service rather than writing it, so on the probe it
             * has to keep its current value or the transition would be judged
             * as having already happened.
             *
             * A PHP clone. Nothing here is saved.
             */
            $writable = $withheld['fields'];
            unset($writable['service_status']);
            $probe = clone $match;
            $probe->forceFill($writable);

            $blockers = $this->serviceStatus->blockersFor($probe, $transition);
            if ($blockers !== []) {
                return [
                    'action' => 'update',
                    'blocked' => $blockers[0],
                    'withheld' => [],
                ];
            }
        }

        $reasons = array_merge($withheld['reasons'], $scope->withheldBy($row));

        return AccountRowDiff::changes($withheld['fields'], $match) === []
            ? ['action' => 'unchanged', 'blocked' => null, 'withheld' => $reasons]
            : ['action' => 'update', 'blocked' => null, 'withheld' => $reasons];
    }

    /**
     * Bounds the file before anything expensive touches it, and says what it is.
     *
     * A workbook is checked for the zip local-file signature as well as its
     * extension: `.xlsx` is a zip container, and a file that is not one is
     * refused here rather than inside a parser that would have to describe it.
     */
    private function assertAcceptableFile(UploadedFile $file): string
    {
        $extension = mb_strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($extension, self::ACCEPTED_EXTENSIONS, true)) {
            throw new InvalidArgumentException(self::ERR_FILE);
        }

        $size = $file->getSize();
        if ($size === false || $size <= 0) {
            throw new InvalidArgumentException(self::ERR_EMPTY);
        }
        if ($size > (int) config('accounts.smart_import.max_file_bytes')) {
            throw new InvalidArgumentException(self::ERR_FILE);
        }

        if (WorkbookRowReader::handles($extension)) {
            $handle = fopen((string) $file->getRealPath(), 'rb');
            $signature = $handle === false ? '' : (string) fread($handle, 4);
            if (is_resource($handle)) {
                fclose($handle);
            }
            if ($signature !== "PK\x03\x04") {
                throw new InvalidArgumentException(self::ERR_FILE);
            }
        }

        return $extension;
    }

    /**
     * Turns a reader-level refusal into this service's own vocabulary.
     *
     * The workbook reader throws its own types because it is used from more than
     * one place; the preview publishes one error contract, so the translation
     * happens once, here.
     */
    private static function translateReaderFailure(Throwable $e): ?string
    {
        return match (true) {
            $e instanceof WorkbookRowLimitExceeded => self::ERR_TOO_MANY_ROWS,
            $e instanceof WorkbookStructureException => $e->errorCode,
            default => null,
        };
    }
}
