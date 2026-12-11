<?php

declare(strict_types=1);

namespace App\Platform\Extensions;

use App\Models\User;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Platform-wide help links — admin-curated URLs surfaced at the top
 * of /extensions. Replaces the per-extension `help_links` JSON column
 * in role.
 *
 * All mutations:
 *   - run inside a transaction so the audit row and the row mutation
 *     succeed/fail together,
 *   - write `created_by_user_id` / `updated_by_user_id` via forceFill,
 *   - emit a stable audit action through AuditLogger so the deny-list
 *     applies to metadata.
 */
final class PlatformHelpLinkService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return Collection<int, PlatformHelpLink> */
    public function listAll(): Collection
    {
        return PlatformHelpLink::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    public function create(User $actor, string $title, string $url, int $sortOrder): PlatformHelpLink
    {
        $title = trim($title);
        $url   = trim($url);
        $this->guardShape($title, $url);

        return DB::transaction(function () use ($actor, $title, $url, $sortOrder): PlatformHelpLink {
            $link = new PlatformHelpLink();
            $link->fill(['title' => $title, 'url' => $url, 'sort_order' => max(0, $sortOrder)]);
            $link->forceFill([
                'created_by_user_id' => $actor->getKey(),
                'updated_by_user_id' => $actor->getKey(),
            ])->save();

            $this->audit->success('platform', 'help_link.created', $actor, [
                'help_link_id' => $link->id,
                'host'         => $this->safeHost($url),
            ]);
            return $link;
        });
    }

    public function update(User $actor, PlatformHelpLink $link, string $title, string $url, int $sortOrder): PlatformHelpLink
    {
        $title = trim($title);
        $url   = trim($url);
        $this->guardShape($title, $url);

        return DB::transaction(function () use ($actor, $link, $title, $url, $sortOrder): PlatformHelpLink {
            $link->fill(['title' => $title, 'url' => $url, 'sort_order' => max(0, $sortOrder)]);
            $link->forceFill(['updated_by_user_id' => $actor->getKey()])->save();

            $this->audit->success('platform', 'help_link.updated', $actor, [
                'help_link_id' => $link->id,
                'host'         => $this->safeHost($url),
            ]);
            return $link;
        });
    }

    public function delete(User $actor, PlatformHelpLink $link): void
    {
        DB::transaction(function () use ($actor, $link): void {
            $id = $link->id;
            $host = $this->safeHost((string) $link->url);
            $link->delete();

            $this->audit->success('platform', 'help_link.deleted', $actor, [
                'help_link_id' => $id,
                'host'         => $host,
            ]);
        });
    }

    private function guardShape(string $title, string $url): void
    {
        if ($title === '') {
            throw new InvalidArgumentException('title_required');
        }
        if ($url === '' || !preg_match('#^https://#i', $url)) {
            throw new InvalidArgumentException('url_invalid');
        }
    }

    /**
     * Audit metadata may carry the URL host (e.g. `youtu.be`) since it is
     * not a customer identifier and helps admins recognize entries in the
     * audit log. Full URLs stay out — they may carry tracking params or
     * private path segments.
     */
    private function safeHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) ? mb_substr($host, 0, 64) : null;
    }
}
