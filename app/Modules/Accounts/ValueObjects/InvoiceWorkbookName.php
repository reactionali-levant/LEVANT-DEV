<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * A classification's name, turned into a workbook filename.
 *
 * The name is operator-authored master data and it becomes a path inside a ZIP
 * that somebody extracts. That is the whole reason this is a value object with
 * its own tests rather than a `str_replace` at the call site.
 *
 * ## What it defends against
 *
 * **Traversal.** `../../etc/passwd` as a classification name must not escape the
 * archive when extracted. Every separator and every `.` run is removed rather
 * than escaped — there is no legitimate classification name containing a path.
 *
 * **Characters the filesystem or ZIP refuses.** Windows rejects `\ / : * ? " <
 * > |` outright and silently drops trailing dots and spaces; a name ending in
 * one would extract to a different file than the archive lists.
 *
 * **Collision.** Two different classifications whose names normalise to the same
 * string must never overwrite one another — that is a whole branch's invoice
 * disappearing, silently, with the file count still looking right. The id is
 * appended when, and only when, two names actually collide, so the ordinary
 * file keeps a clean readable name.
 *
 * ## What it deliberately does NOT do
 *
 * Transliterate. The names are Arabic and the people opening these files read
 * Arabic; `tasnif-abu-muhammad.xlsx` would be unusable to them. Unicode is
 * preserved and only the genuinely dangerous characters are removed.
 */
final readonly class InvoiceWorkbookName
{
    /** The bucket for rows with no resolvable classification. */
    public const UNCLASSIFIED = 'غير_مصنف';

    /**
     * The bucket for every free (مجاني) row in the period, whatever its
     * classification.
     *
     * ONE file, deliberately, and not one free file per classification. Finance
     * asked for the free devices in a single place they can read down; splitting
     * them per branch would scatter a short list across every workbook in the
     * archive and make "which devices are we not billing for" a question you
     * answer by opening twelve files.
     *
     * The rows keep their التصنيف and الجهة cells, so the branch information is
     * not lost by putting them together — it moves from the filename onto the
     * row, where it is still readable.
     */
    public const FREE = 'مجاني';

    /**
     * Stems this class owns, which a classification may therefore not take.
     *
     * A classification named «مجاني» — or «غير مصنف» — normalises to exactly the
     * bucket stem beside it, and the two would be written to one filename inside
     * the ZIP. That is a whole branch's invoice silently merged into the free
     * list, or the unclassified list swallowing a real classification, with the
     * file count still looking correct.
     *
     * It is the same failure `forClassifications()` already resolves between two
     * colliding classifications, from a different direction: the bucket names
     * are just names that were taken first. So they are counted as taken.
     *
     * @var list<string>
     */
    private const RESERVED_STEMS = [self::UNCLASSIFIED, self::FREE];

    /** Reserved on Windows whatever the extension. */
    private const RESERVED = [
        'CON', 'PRN', 'AUX', 'NUL',
        'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9',
        'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9',
    ];

    /**
     * Long enough for any real branch name, short enough that the name plus a
     * collision suffix and `.xlsx` stays inside the 255-byte path component
     * limit even in UTF-8, where one Arabic letter costs two bytes.
     */
    private const MAX_LENGTH = 80;

    private function __construct(public string $value) {}

    /**
     * One workbook name per classification, collisions resolved deterministically.
     *
     * Resolved for the whole SET rather than one name at a time, because a
     * collision is a property of the set: you cannot know that «الشمال» needs a
     * suffix until you have seen the other «الشمال/» beside it.
     *
     * @param  array<int,string|null>  $namesById  classification id => name
     * @return array<int,string> classification id => filename stem
     */
    public static function forClassifications(array $namesById): array
    {
        $normalised = [];
        foreach ($namesById as $id => $name) {
            $normalised[$id] = self::normalise((string) ($name ?? ''), $id);
        }

        $counts = array_count_values($normalised);

        $resolved = [];
        foreach ($normalised as $id => $stem) {
            /*
             * The id only appears where it has to. A suffix on every file would
             * make the ordinary case unreadable to the person opening the ZIP,
             * and the ordinary case is every file.
             *
             * A reserved stem always collides, even alone: `غير_مصنف` and
             * `مجاني` are this archive's own buckets and a classification
             * cannot be given the same filename as one of them.
             */
            $collides = ($counts[$stem] ?? 0) > 1
                || in_array($stem, self::RESERVED_STEMS, true);

            $resolved[$id] = $collides ? $stem.'-'.$id : $stem;
        }

        return $resolved;
    }

    public static function unclassified(): self
    {
        return new self(self::UNCLASSIFIED);
    }

    public static function free(): self
    {
        return new self(self::FREE);
    }

    /** The stem for one name, with no collision handling. */
    public static function of(string $name, int $fallbackId = 0): self
    {
        return new self(self::normalise($name, $fallbackId));
    }

    private static function normalise(string $name, int $fallbackId): string
    {
        // Control characters first: a newline or a NUL inside a ZIP entry name
        // is how an archive lists one path and writes another.
        $clean = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';

        // Separators and traversal. Removed rather than replaced: no real
        // classification name contains a path, so there is nothing to preserve.
        $clean = str_replace(['/', '\\', ':', '*', '?', '"', '<', '>', '|'], ' ', $clean);
        $clean = preg_replace('/\.{2,}/u', ' ', $clean) ?? '';

        // Collapse whitespace into single underscores so the name survives a
        // shell, a URL and a human reading it aloud.
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');
        $clean = str_replace(' ', '_', $clean);

        // Windows silently drops trailing dots and spaces, so a name ending in
        // one would extract to a different file than the archive lists.
        $clean = rtrim($clean, ". \t");

        if (mb_strlen($clean) > self::MAX_LENGTH) {
            $clean = rtrim(mb_substr($clean, 0, self::MAX_LENGTH), '._');
        }

        if (in_array(mb_strtoupper($clean), self::RESERVED, true)) {
            $clean .= '_';
        }

        /*
         * A name that normalises to nothing still needs a file. Falling back to
         * the id keeps the row in the ZIP under a name somebody can trace back
         * to a classification, which beats dropping a branch's invoice because
         * its name was punctuation.
         */
        return $clean === '' ? 'تصنيف-'.$fallbackId : $clean;
    }
}
