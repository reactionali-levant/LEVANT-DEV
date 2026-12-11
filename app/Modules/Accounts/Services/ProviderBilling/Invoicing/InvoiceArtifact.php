<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling\Invoicing;

/**
 * The ZIP a revision IS, and the digest that proves it.
 *
 * A revision without its artifact is a financial document the system claims
 * exists and cannot produce, so this is built BEFORE the batch is persisted and
 * the batch cannot be written without it. `zip_disk_path` and `zip_sha256` are
 * NOT NULL for the same reason: the invariant belongs in the schema rather than
 * in every caller's memory.
 *
 * The digest is over the archive bytes. It is what lets anybody check, later,
 * that the file on disk is still the file the revision was cut from — a ZIP is
 * the one artifact here that leaves the database entirely.
 */
final readonly class InvoiceArtifact
{
    public function __construct(
        /** Relative to the `classification_invoices` disk, never an absolute path. */
        public string $diskPath,
        public string $sha256,
        /** Workbooks inside the archive, غير_مصنف included when it exists. */
        public int $fileCount,
    ) {}
}
