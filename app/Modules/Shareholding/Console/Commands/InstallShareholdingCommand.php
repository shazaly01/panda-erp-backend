<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Console\Commands;

use App\Modules\Shareholding\Database\Seeders\ShareholdingPermissionsSeeder;
use App\Modules\Shareholding\Database\Seeders\ShareholdingSequenceSeeder;
use App\Modules\Shareholding\Services\ShareholdingInstaller;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallShareholdingCommand extends Command
{
    protected $signature = 'shareholding:install
        {--equity-parent=3 : كود الحساب الرئيسي لحقوق الملكية}
        {--liability-parent=214 : كود الحساب الرئيسي للالتزامات المتداولة الأخرى}';

    protected $description = 'تجهيز موديول المساهمين: الحسابات والتوجيه المحاسبي والصلاحيات والترقيم (آمن للتكرار)';

    public function handle(ShareholdingInstaller $installer): int
    {
        try {
            $accounts = DB::transaction(function () use ($installer): array {
                (new ShareholdingPermissionsSeeder())->run();
                (new ShareholdingSequenceSeeder())->run();

                return $installer->installAccounts((string) $this->option('equity-parent'), (string) $this->option('liability-parent'));
            });
        } catch (ValidationException $e) {
            $this->error($e->getMessage());
            $this->line('حدّد الكود الصحيح من شجرة الحسابات: --equity-parent=... --liability-parent=...');

            return self::FAILURE;
        }

        $this->table(['المفتاح', 'الحساب', 'الحالة'], array_map(
            fn (string $key, array $row): array => [$key, "{$row['account']->code} - {$row['account']->name}", $row['created'] ? 'أُنشئ' : 'موجود'],
            array_keys($accounts),
            $accounts
        ));

        if (! config('shareholding.enabled')) {
            $this->warn('الموديول مغلق. لتفعيله أضف SHAREHOLDING_ENABLED=true في ملف البيئة ثم نفّذ php artisan optimize:clear');
        }

        return self::SUCCESS;
    }
}
