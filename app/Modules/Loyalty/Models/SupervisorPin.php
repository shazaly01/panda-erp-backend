<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * الرمز السري للمشرف الذي يوافق على الدفع بالنقاط، محفوظ مشفّراً باتجاه واحد
 */
class SupervisorPin extends Model
{
    protected $table = 'loy_supervisor_pins';

    protected $fillable = ['user_id', 'pin_hash', 'failed_attempts', 'locked_until'];

    protected $hidden = ['pin_hash'];

    protected function casts(): array
    {
        return [
            'user_id'         => 'integer',
            'pin_hash'        => 'hashed',
            'failed_attempts' => 'integer',
            'locked_until'    => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }
}
