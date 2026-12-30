<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use App\Modules\HR\Models\Employee;
use Illuminate\Database\Eloquent\Relations\HasOne;

class User extends Authenticatable
{
    use HasFactory, Notifiable, SoftDeletes, HasRoles, HasApiTokens;

    protected string $guard_name = 'api';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'full_name',
        'username',
        'email',
        'password',
        'phone',
        'status',
        'default_cost_center_id',
        'default_warehouse_id',
        'default_box_id',
        'default_bank_account_id',
        'default_pos_terminal_id',
        'stock_control',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at'       => 'datetime',
            'phone_verified_at'       => 'datetime',
            'password'                => 'hashed',
            'default_pos_terminal_id' => 'integer',
            'stock_control'           => 'boolean',
        ];
    }

    /**
     * الملف الوظيفي المرتبط بهذا المستخدم
     */
    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    /**
     * رقم الموظف صاحب الحساب، أو null إن لم يُربط الحساب بموظف (الربط محفوظ في employees.user_id)
     */
    public function getEmployeeIdAttribute(): ?int
    {
        return $this->employee?->id;
    }

    public function defaultCostCenter()
    {
        return $this->belongsTo(\App\Modules\Accounting\Models\CostCenter::class, 'default_cost_center_id');
    }

    public function defaultWarehouse()
    {
        return $this->belongsTo(\App\Modules\Inventory\Models\Warehouse::class, 'default_warehouse_id');
    }

    public function defaultBox()
    {
        return $this->belongsTo(\App\Modules\Accounting\Models\Box::class, 'default_box_id');
    }

    public function defaultBankAccount()
    {
        return $this->belongsTo(\App\Modules\Accounting\Models\BankAccount::class, 'default_bank_account_id');
    }

    public function defaultPosTerminal()
    {
        return $this->belongsTo(\App\Modules\Sales\Models\PosTerminal::class, 'default_pos_terminal_id');
    }
}