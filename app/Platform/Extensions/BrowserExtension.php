<?php

declare(strict_types=1);

namespace App\Platform\Extensions;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int          $id
 * @property string       $key
 * @property string       $name
 * @property string|null  $description
 * @property string       $status            'active' | 'coming_soon' | 'disabled'
 * @property string|null  $install_instructions
 * @property string|null  $pairing_url
 * @property string|null  $tokens_url
 * @property string|null  $download_path     relative path under storage/app/private (e.g. extensions/foo.zip)
 * @property int          $sort_order
 */
class BrowserExtension extends Model
{
    public const STATUS_ACTIVE      = 'active';
    public const STATUS_COMING_SOON = 'coming_soon';
    public const STATUS_DISABLED    = 'disabled';

    public const STATUSES = [
        self::STATUS_ACTIVE,
        self::STATUS_COMING_SOON,
        self::STATUS_DISABLED,
    ];

    protected $fillable = [
        'key',
        'name',
        'description',
        'status',
        'install_instructions',
        'help_links',
        'pairing_url',
        'tokens_url',
        'download_path',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'help_links' => 'array',
        ];
    }

    public function isActive(): bool      { return $this->status === self::STATUS_ACTIVE; }
    public function isVisible(): bool     { return $this->status !== self::STATUS_DISABLED; }
}
