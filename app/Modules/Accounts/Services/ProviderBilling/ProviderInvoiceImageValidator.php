<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * What may be stored as invoice evidence, decided from the BYTES.
 *
 * ## The extension is not the authority on what it uploaded
 *
 * A multipart part carries a filename and a Content-Type, and a client writes
 * both. `$file->getMimeType()` in Laravel already sniffs rather than trusting
 * the header, but `$file->getClientOriginalExtension()` does not, and a rule
 * written against the extension accepts `invoice.png` containing anything at
 * all. So this reads the file twice — `finfo` for the MIME and
 * `getimagesize()` for the image structure — and both must agree.
 *
 * ## Why SVG is refused by name
 *
 * SVG is XML, and XML that a browser executes: `<svg><script>` runs, and an
 * external entity reads server files if anything downstream ever parses it. It
 * is also the format most likely to slip through a naive check, because it
 * sniffs as `image/svg+xml` and every human reading the allow-list thinks
 * "image". Finance viewing an invoice never needs a vector, so it is simply not
 * on the list — and `getimagesize()` fails on it anyway, which is the second
 * gate.
 *
 * HTML, PDF, archives and everything else fail for the ordinary reason: they
 * are not in the allow-list.
 */
final readonly class ProviderInvoiceImageValidator
{
    public const ERR_TYPE = 'unsupported_invoice_image_type';

    public const ERR_TOO_LARGE = 'invoice_image_too_large';

    public const ERR_UNREADABLE = 'invoice_image_unreadable';

    /** MIME => the extension this server gives the stored file. */
    private const ALLOWED = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** The `getimagesize()` constants matching the allow-list above. */
    private const ALLOWED_IMAGE_TYPES = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    /**
     * @return array{mime:string,extension:string,bytes:int,sha256:string}
     *
     * @throws InvalidArgumentException ERR_TYPE | ERR_TOO_LARGE | ERR_UNREADABLE
     */
    public function inspect(UploadedFile $file): array
    {
        if (! $file->isValid()) {
            throw new InvalidArgumentException(self::ERR_UNREADABLE);
        }

        $path = $file->getRealPath();
        if ($path === false || ! is_readable($path)) {
            throw new InvalidArgumentException(self::ERR_UNREADABLE);
        }

        $bytes = (int) filesize($path);
        $max = (int) config('accounts.provider_billing.evidence.max_bytes', 10 * 1024 * 1024);
        if ($bytes <= 0 || $bytes > $max) {
            throw new InvalidArgumentException(self::ERR_TOO_LARGE);
        }

        /*
         * Gate one: what the bytes actually are.
         *
         * `finfo` reads the magic, so a PNG header on a file named `.jpg` is
         * reported as PNG and an HTML document is reported as HTML however it
         * is named or declared.
         */
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $sniffed = $finfo === false ? false : finfo_file($finfo, $path);
        if ($finfo !== false) {
            finfo_close($finfo);
        }
        if (! is_string($sniffed) || ! isset(self::ALLOWED[$sniffed])) {
            throw new InvalidArgumentException(self::ERR_TYPE);
        }

        /*
         * Gate two: it is structurally an image of that kind.
         *
         * `finfo` alone can be satisfied by a few valid magic bytes followed by
         * anything. `getimagesize()` parses the header properly and fails on a
         * truncated or hand-assembled file, and it fails on SVG regardless of
         * how the first gate read it.
         */
        $info = @getimagesize($path);
        if ($info === false
            || ! isset($info[2])
            || ! in_array($info[2], self::ALLOWED_IMAGE_TYPES, true)
            || $this->mimeFor($info[2]) !== $sniffed) {
            throw new InvalidArgumentException(self::ERR_TYPE);
        }

        $digest = hash_file('sha256', $path);
        if ($digest === false) {
            throw new InvalidArgumentException(self::ERR_UNREADABLE);
        }

        return [
            'mime' => $sniffed,
            'extension' => self::ALLOWED[$sniffed],
            'bytes' => $bytes,
            'sha256' => $digest,
        ];
    }

    /**
     * A filename safe to put in a ZIP entry, a header and a database column.
     *
     * The original is kept for the human who opens the archive, and is treated
     * as hostile: a supplier's phone produces the name, and a name is the one
     * part of an upload that later gets concatenated into a path, a
     * `Content-Disposition` and a zip entry.
     *
     * Everything outside `[A-Za-z0-9._-]` goes, including the separators that
     * make `../` and the CR/LF that would split a header. A leading dot is
     * dropped so the result is never a hidden file, and the whole thing is
     * bounded — it is a label, not a path, and nothing is ever read from it.
     */
    public function safeName(string $original): string
    {
        $base = basename(str_replace('\\', '/', $original));
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '_', $base) ?? '';
        $clean = ltrim($clean, '.');
        $clean = trim($clean, '_');

        if ($clean === '') {
            $clean = 'invoice';
        }

        return mb_substr($clean, 0, 120);
    }

    private function mimeFor(int $imageType): string
    {
        return match ($imageType) {
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
            default => '',
        };
    }
}
