<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Audit log row for every code request, regardless of source.
 *
 * Stored fields are intentionally minimal — never the verification code, the
 * mailbox password, the Telegram bot token, or email body content.
 *
 * @property int         $id
 * @property int|null    $user_id
 * @property string      $email
 * @property string      $alias_input
 * @property string      $source              one of api|telegram|extension|web
 * @property string|null $source_identifier   ip, telegram chat id, etc.
 * @property bool        $success
 * @property string      $status              CodeResult::STATUS_* or 'forbidden'
 */
class CodeRequestLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'email',
        'alias_input',
        'source',
        'source_identifier',
        'success',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
