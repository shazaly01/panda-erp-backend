<?php

declare(strict_types=1);

namespace App\Modules\Projects\Console\Commands;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Services\MappedAccountInstaller;
use App\Modules\Projects\Database\Seeders\ProjectsPermissionsSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InstallProjectsCommand extends Command
{
    protected $signature = 'projects:install
        {--cost-parent=5 : كود الحساب الرئيسي لتكاليف التشغيل المباشرة}
        {--expense-parent=61 : كود الحساب الرئيسي للمصروفات الإدارية}
        {--liability-parent=214 : كود الحساب الرئيسي للالتزامات المتداولة الأخرى}';

    protected $description = 'تجهيز موديول المشاريع: الحسابات والتوجيه المحاسبي والصلاحيات (آمن للتكرار)';

    public function handle(MappedAccountInstaller $installer): int
    {
        try {
            $accounts = DB::transaction(function () use ($installer): array {
                (new ProjectsPermissionsSeeder())->run();

                return $installer->install([
                    'inventory_issue_expense' => [
                        'name' => 'مواد مصروفة للمشاريع ومراكز التكلفة', 'type' => AccountType::EXPENSE, 'nature' => AccountNature::Debit,
                        'parent_code' => (string) $this->option('cost-parent'),
                    ],
                    'projects_supervisors_expense' => [
                        'name' => 'نصيب مشرفي المشاريع', 'type' => AccountType::EXPENSE, 'nature' => AccountNature::Debit,
                        'parent_code' => (string) $this->option('expense-parent'),
                    ],
                    'projects_supervisors_payable' => [
                        'name' => 'مستحقات مشرفي المشاريع', 'type' => AccountType::LIABILITY, 'nature' => AccountNature::Credit,
                        'parent_code' => (string) $this->option('liability-parent'), 'subledger_type' => SubledgerType::ProjectSupervisor->value,
                    ],
                ]);
            });
        } catch (ValidationException $e) {
            $this->error($e->getMessage());
            $this->line('حدّد الكود الصحيح من شجرة الحسابات: --cost-parent=... --expense-parent=... --liability-parent=...');

            return self::FAILURE;
        }

        $this->table(['المفتاح', 'الحساب', 'الحالة'], array_map(
            fn (string $key, array $row): array => [$key, "{$row['account']->code} - {$row['account']->name}", $row['created'] ? 'أُنشئ' : 'موجود'],
            array_keys($accounts),
            $accounts
        ));

        if (! config('projects.enabled')) {
            $this->warn('الموديول مغلق. لتفعيله أضف PROJECTS_ENABLED=true في ملف البيئة ثم نفّذ php artisan optimize:clear');
        }

        return self::SUCCESS;
    }
}
