<?php

declare(strict_types=1);

namespace App\Platform\Admin;

use App\Http\Controllers\Controller;
use App\Platform\Audit\AuditLogger;
use App\Platform\Extensions\BrowserExtension;
use App\Platform\Extensions\ExtensionRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin CRUD for browser_extensions. All routes are gated by
 * (auth + 2fa.verified + admin) at the routing layer; the destructive
 * write paths additionally require fresh 2FA.
 *
 * Strict input validation:
 *   - key: lowercase letters, digits, dash only (matches Chrome ext naming)
 *   - status: enum
 *   - pairing_url / tokens_url: must be internal paths (start with /, no scheme)
 *   - download_path: must live under storage/app/private/extensions and end in .zip
 *
 * Audit actions written:
 *   extension.created, extension.updated, extension.deleted,
 *   extension.enabled, extension.disabled (status transitions)
 */
class ExtensionsAdminController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        $rows = BrowserExtension::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (BrowserExtension $e) => $this->shape($e))
            ->values();

        return response()->json([
            'extensions' => $rows,
            'statuses'   => BrowserExtension::STATUSES,
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $e = BrowserExtension::find($id);
        if (!$e) {
            return $this->notFound();
        }
        return response()->json(['extension' => $this->shape($e)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);

        $e = BrowserExtension::create($data);

        $this->audit->success('platform', 'extension.created', $request->user(), [
            'extension_id'  => $e->id,
            'extension_key' => $e->key,
        ]);

        return response()->json(['extension' => $this->shape($e)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $e = BrowserExtension::find($id);
        if (!$e) {
            return $this->notFound();
        }

        $data = $this->validated($request, $e->id);

        $statusChanged = $data['status'] !== $e->status;
        $oldStatus = $e->status;

        $e->fill($data)->save();

        $this->audit->success('platform', 'extension.updated', $request->user(), [
            'extension_id'  => $e->id,
            'extension_key' => $e->key,
            'changed_status'=> $statusChanged,
        ]);

        if ($statusChanged) {
            // Emit a clearer dedicated audit row for enable / disable
            // transitions so an operator doesn't have to read metadata.
            if ($e->status === BrowserExtension::STATUS_DISABLED) {
                $this->audit->success('platform', 'extension.disabled', $request->user(), [
                    'extension_id'  => $e->id,
                    'extension_key' => $e->key,
                ]);
            } elseif ($oldStatus === BrowserExtension::STATUS_DISABLED) {
                $this->audit->success('platform', 'extension.enabled', $request->user(), [
                    'extension_id'  => $e->id,
                    'extension_key' => $e->key,
                ]);
            }
        }

        return response()->json(['extension' => $this->shape($e)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $e = BrowserExtension::find($id);
        if (!$e) {
            return $this->notFound();
        }
        $key = $e->key;
        $e->delete();

        $this->audit->success('platform', 'extension.deleted', $request->user(), [
            'extension_id'  => $id,
            'extension_key' => $key,
        ]);

        return response()->json(['ok' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?int $existingId = null): array
    {
        // Pre-strip help-link rows where BOTH title and url are blank.
        // The admin form ships a fresh empty row when the user clicks
        // "+ إضافة رابط" so they have somewhere to type; we don't want
        // that empty stub to fail required_with validation. Rows where
        // ONE of the two is filled still go through validation and
        // surface a clean error to the admin.
        $links = $request->input('help_links');
        if (is_array($links)) {
            $cleaned = array_values(array_filter($links, fn ($r) =>
                is_array($r) && (
                    trim((string) ($r['title'] ?? '')) !== '' ||
                    trim((string) ($r['url']   ?? '')) !== ''
                )
            ));
            $request->merge(['help_links' => $cleaned]);
        }

        $data = $request->validate([
            'key' => [
                'required', 'string', 'max:64',
                'regex:/^[a-z0-9](?:[a-z0-9\-]*[a-z0-9])?$/',
                Rule::unique('browser_extensions', 'key')->ignore($existingId),
            ],
            'name'                  => ['required', 'string', 'max:120'],
            'description'           => ['nullable', 'string', 'max:2000'],
            'status'                => ['required', Rule::in(BrowserExtension::STATUSES)],
            'install_instructions'  => ['nullable', 'string', 'max:5000'],
            'pairing_url'           => ['nullable', 'string', 'max:200'],
            'tokens_url'            => ['nullable', 'string', 'max:200'],
            'download_path'         => ['nullable', 'string', 'max:200'],
            'sort_order'            => ['nullable', 'integer', 'between:-1000,10000'],
            // Help links — admin-curated URLs (install guide, video
            // walkthroughs, change log, etc.) shown on the Hub card.
            // Hard cap at 20 per extension to keep the card calm.
            'help_links'                => ['nullable', 'array', 'max:20'],
            'help_links.*.title'        => ['required_with:help_links.*', 'string', 'max:120'],
            'help_links.*.url'          => [
                'required_with:help_links.*',
                'string',
                'max:500',
                // Only http(s) URLs — extension/javascript/data schemes
                // are refused so a stray entry can never become an
                // injection vector when rendered as <a href>.
                'regex:#^https?://[^\s]+$#i',
            ],
        ], [
            'key.regex'             => __('platform.extensions.invalid_key'),
            'help_links.*.url.regex'=> __('platform.extensions.invalid_help_link_url'),
        ]);

        // Internal-only URLs: must start with `/`, no scheme, no host.
        foreach (['pairing_url', 'tokens_url'] as $f) {
            $val = $data[$f] ?? null;
            if ($val === null || $val === '') {
                $data[$f] = null;
                continue;
            }
            if ($val[0] !== '/' || preg_match('#^//|^[a-z]+://#i', $val)) {
                throw ValidationException::withMessages([
                    $f => __('platform.extensions.invalid_url'),
                ]);
            }
            if (strlen($val) > 200) {
                throw ValidationException::withMessages([
                    $f => __('platform.extensions.invalid_url'),
                ]);
            }
        }

        // Download path: must stay inside storage/app/private/extensions.
        $download = $data['download_path'] ?? null;
        if ($download !== null && $download !== '') {
            if (!ExtensionRegistry::isAcceptableDownloadPath($download)) {
                throw ValidationException::withMessages([
                    'download_path' => __('platform.extensions.invalid_download_path'),
                ]);
            }
        } else {
            $data['download_path'] = null;
        }

        if (!isset($data['sort_order'])) {
            $data['sort_order'] = 0;
        }

        // Strip any link rows that arrived empty (the admin form sends
        // a fresh row for "+ add link" and we don't want to persist it
        // if the user didn't fill anything in). Whatever survives is
        // already validated above.
        if (array_key_exists('help_links', $data)) {
            if (is_array($data['help_links'])) {
                $data['help_links'] = array_values(array_filter(
                    $data['help_links'],
                    fn ($r) => is_array($r)
                        && trim((string) ($r['title'] ?? '')) !== ''
                        && trim((string) ($r['url']   ?? '')) !== '',
                ));
                $data['help_links'] = array_map(fn ($r) => [
                    'title' => trim((string) $r['title']),
                    'url'   => trim((string) $r['url']),
                ], $data['help_links']);
                if (empty($data['help_links'])) $data['help_links'] = null;
            } else {
                $data['help_links'] = null;
            }
        }

        return $data;
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => __('platform.extensions.not_found'),
            'code'    => 'extension_not_found',
        ], 404);
    }

    /**
     * @return array<string, mixed>
     */
    private function shape(BrowserExtension $e): array
    {
        return [
            'id'                   => $e->id,
            'key'                  => $e->key,
            'name'                 => $e->name,
            'description'          => $e->description,
            'status'               => $e->status,
            'install_instructions' => $e->install_instructions,
            'help_links'           => ExtensionRegistry::normalizeHelpLinks($e->help_links),
            'pairing_url'          => $e->pairing_url,
            'tokens_url'           => $e->tokens_url,
            'download_path'        => $e->download_path,
            'sort_order'           => $e->sort_order,
            'has_download'         => app(ExtensionRegistry::class)->resolveDownloadPathForRow($e) !== null,
            'created_at'           => $e->created_at?->toIso8601String(),
            'updated_at'           => $e->updated_at?->toIso8601String(),
        ];
    }
}
