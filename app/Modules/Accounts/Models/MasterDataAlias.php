<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An approved spelling variant pointing at a master-data record. Never created
 * automatically — an operator confirms each one.
 *
 * @property string $level
 * @property string $alias_normalized
 * @property int $target_id
 */
final class MasterDataAlias extends Model
{
    protected $table = 'master_data_aliases';

    protected $guarded = ['id'];
}
