<?php

declare(strict_types=1);

namespace App\Modules\Studies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * إشعار لكل الهواتف أو لهواتف ولاية واحدة
 */
class Broadcast extends Model
{
    public const QUEUED = 'queued';
    public const SENT = 'sent';

    protected $table = 'std_broadcasts';

    protected $fillable = ['title', 'body', 'study_id', 'region_id', 'status', 'last_device_id', 'sent_count', 'failed_count', 'sent_at', 'created_by'];

    protected $attributes = ['status' => self::QUEUED];

    protected function casts(): array
    {
        return [
            'study_id'       => 'integer',
            'region_id'      => 'integer',
            'last_device_id' => 'integer',
            'sent_count'     => 'integer',
            'failed_count'   => 'integer',
            'sent_at'        => 'datetime',
        ];
    }

    public function study(): BelongsTo
    {
        return $this->belongsTo(Study::class)->withTrashed();
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class)->withTrashed();
    }
}
