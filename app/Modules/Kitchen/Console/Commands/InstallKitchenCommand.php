<?php

declare(strict_types=1);

namespace App\Modules\Kitchen\Console\Commands;

use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Kitchen\Database\Seeders\KitchenPermissionsSeeder;
use Illuminate\Console\Command;

class InstallKitchenCommand extends Command
{
    protected $signature = 'kitchen:install';

    protected $description = 'تجهيز موديول الإنتاج: الصلاحيات وفحص الحساب الرئيسي للمواد الخام (آمن للتكرار)';

    public function handle(): int
    {
        (new KitchenPermissionsSeeder())->run();
        $this->info('الصلاحيات جاهزة. حساب المواد الخام لكل قسم يُنشأ عند إضافته.');

        $code = (string) config('kitchen.expense_parent_code');
        $parent = Account::query()->where('code', $code)->first();

        if ($parent === null || $parent->type !== AccountType::EXPENSE || $parent->is_transactional) {
            $this->error("لا يوجد حساب مصروفات رئيسي بالكود ({$code}). حدّد الكود الصحيح في ملف البيئة: KITCHEN_EXPENSE_PARENT=...");

            return self::FAILURE;
        }

        $this->line("حسابات الأقسام ستُنشأ تحت: {$parent->code} - {$parent->name}");

        if (! config('kitchen.enabled')) {
            $this->warn('الموديول مغلق. لتفعيله أضف KITCHEN_ENABLED=true في ملف البيئة ثم نفّذ php artisan optimize:clear');
        }

        return self::SUCCESS;
    }
}
