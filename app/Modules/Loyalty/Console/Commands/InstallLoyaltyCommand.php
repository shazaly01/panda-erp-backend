<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Console\Commands;

use App\Modules\Loyalty\Database\Seeders\LoyaltyPermissionsSeeder;
use App\Modules\Loyalty\Database\Seeders\LoyaltySequenceSeeder;
use App\Modules\Loyalty\Services\LoyaltyInstaller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallLoyaltyCommand extends Command
{
    protected $signature = 'loyalty:install
        {--liability-parent=214 : كود الحساب الرئيسي للالتزامات المتداولة الأخرى}
        {--expense-parent=61 : كود الحساب الرئيسي للمصروفات}';

    protected $description = 'تجهيز موديول ولاء العملاء: الصلاحيات والترقيم والحسابات والإعدادات والمستويات (آمن للتكرار)';

    public function handle(LoyaltyInstaller $installer): int
    {
        try {
            $accounts = DB::transaction(function () use ($installer): array {
                (new LoyaltyPermissionsSeeder())->run();
                (new LoyaltySequenceSeeder())->run();

                return $installer->install((string) $this->option('liability-parent'), (string) $this->option('expense-parent'));
            });
        } catch (ValidationException $e) {
            $this->error($e->getMessage());
            $this->line('حدّد الكود الصحيح من شجرة الحسابات: --liability-parent=... --expense-parent=...');

            return self::FAILURE;
        }

        $this->table(['المفتاح', 'الحساب', 'الحالة'], array_map(
            fn (string $key, array $row): array => [$key, "{$row['account']->code} - {$row['account']->name}", $row['created'] ? 'أُنشئ' : 'موجود'],
            array_keys($accounts),
            $accounts
        ));

        if (! config('loyalty.enabled')) {
            $this->warn('الموديول مغلق. لتفعيله أضف LOYALTY_ENABLED=true في ملف البيئة ثم نفّذ php artisan optimize:clear');
        }

        return self::SUCCESS;
    }
}
