<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * هاتف يستقبل الإشعارات، دون أي بيانات عن صاحبه
 */
class AppDevice extends Model
{
    protected $table = 'std_devices';

    protected $fillable = ['fcm_token', 'platform', 'app_version', 'region_id', 'last_seen_at'];

    protected function casts(): array
    {
        return ['region_id' => 'integer', 'last_seen_at' => 'datetime'];
    }
}
