<?php

declare(strict_types=1);

namespace App\Platform\Web;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditLogger;
use App\Platform\Extensions\ExtensionRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 *  GET /api/platform/extensions/{key}/download
 *
 * Streams a packaged extension ZIP if one is configured and exists in the
 * allow-listed location (see ExtensionRegistry::resolveDownloadPath).
 *
 * Security:
 *   - Auth + 2fa.verified middleware applied at the route level.
 *   - The path comes from server-side config, NEVER from the request, so
 *     there's no path traversal surface.
 *   - The registry refuses paths that escape the allow-listed root or
 *     don't end in .zip.
 *   - Audit row written on each download (extension.download).
 */
class ExtensionDownloadController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function show(Request $request, string $key, ExtensionRegistry $registry): Response
    {
        $entry = $registry->find($key);
        if (!$entry || !$entry->isVisible()) {
            return response()->json([
                'message' => __('platform.extensions.not_found'),
                'code'    => 'extension_not_found',
            ], 404);
        }

        $path = $registry->resolveDownloadPathForRow($entry);
        if ($path === null) {
            // No packaged ZIP available — the UI should fall back to install
            // instructions. We return 404 with a stable code so the SPA can
            // disable the download button if it wasn't already.
            return response()->json([
                'message' => __('platform.extensions.no_download'),
                'code'    => 'no_download',
            ], 404);
        }

        $this->audit->success('platform', 'extension.download', $request->user(), [
            'extension_key' => $key,
            'size_bytes'    => @filesize($path) ?: null,
        ]);

        $filename = sprintf('%s.zip', preg_replace('/[^A-Za-z0-9_\-]/', '-', $key));

        return (new BinaryFileResponse($path))
            ->setContentDisposition(
                \Symfony\Component\HttpFoundation\HeaderUtils::DISPOSITION_ATTACHMENT,
                $filename,
            );
    }
}
