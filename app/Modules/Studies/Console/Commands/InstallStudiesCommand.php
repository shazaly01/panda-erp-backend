<?php

declare(strict_types=1);

namespace App\Modules\Studies\Console\Commands;

use App\Modules\Studies\Database\Seeders\RegionsSeeder;
use App\Modules\Studies\Database\Seeders\StudiesPermissionsSeeder;
use App\Modules\Studies\Models\StudySettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class InstallStudiesCommand extends Command
{
    protected $signature = 'studies:install';

    protected $description = 'تجهيز موديول دراسات الجدوى: الصلاحيات والولايات والإعدادات (آمن للتكرار)';

    public function handle(): int
    {
        DB::transaction(function (): void {
            (new StudiesPermissionsSeeder())->run();
            (new RegionsSeeder())->run();
            StudySettings::current();
        });

        $this->info('جُهّز موديول الدراسات. افتح الولايات التي تغطيها من شاشة الأسعار.');

        if (! config('studies.enabled')) {
            $this->warn('الموديول مغلق. لتفعيله أضف STUDIES_ENABLED=true في ملف البيئة ثم نفّذ php artisan optimize:clear');
        }
        if (! config('projects.enabled')) {
            $this->warn('لبدء مشروع من دراسة يلزم تفعيل موديول المشاريع: PROJECTS_ENABLED=true ثم php artisan projects:install');
        }

        return self::SUCCESS;
    }
}
