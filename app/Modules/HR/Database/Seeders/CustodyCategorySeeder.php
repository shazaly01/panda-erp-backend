<?php

declare(strict_types=1);

namespace App\Modules\HR\Database\Seeders;

use App\Modules\HR\Models\CustodyCategory;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustodyCategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            [
                'code' => 'IT',
                'name' => 'أجهزة تقنية وحواسيب',
                'description' => 'لابتوبات، أجهزة مكتبية، شاشات، هواتف عمل، طابعات، وأجهزة شبكات',
                'is_active' => true,
            ],
            [
                'code' => 'MACH',
                'name' => 'آلات ومعدات تشغيلية',
                'description' => 'آلات ورش ومصانع، مولدات، أجهزة قياس، ومعدات ثقيلة أو متوسطة',
                'is_active' => true,
            ],
            [
                'code' => 'VEH',
                'name' => 'مركبات ووسائل نقل',
                'description' => 'سيارات الشركة، دراجات توصيل، وشاحنات',
                'is_active' => true,
            ],
            [
                'code' => 'TOOLS',
                'name' => 'أدوات وعدد عمل',
                'description' => 'شنط عدد، دريلات، أدوات صيانة، ومعدات سلامة مهنية',
                'is_active' => true,
            ],
            [
                'code' => 'FURN',
                'name' => 'أثاث وتجهيزات مكتبية',
                'description' => 'مكاتب، خزائن، وأجهزة مكتبية مخصصة للموظفين',
                'is_active' => true,
            ],
            [
                'code' => 'OTHER',
                'name' => 'عهد أخرى',
                'description' => 'مفاتيح، بطاقات دخول، وأي عهد عينية أخرى',
                'is_active' => true,
            ],
        ];

        foreach ($categories as $category) {
            CustodyCategory::withTrashed()->updateOrCreate(
                ['code' => $category['code']],
                [
                    'name' => $category['name'],
                    'description' => $category['description'],
                    'is_active' => $category['is_active'],
                    'deleted_at' => null,
                ]
            );
        }

        // ضمان وجود تسلسل الترقيم التلقائي للعهد في جدول sequences
        if (Schema::hasTable('sequences')) {
            $now = Carbon::now();
            $exists = DB::table('sequences')
                ->where('model', 'hr_custody')
                ->whereNull('branch_id')
                ->exists();

            if (! $exists) {
                DB::table('sequences')->insert([
                    'model' => 'hr_custody',
                    'branch_id' => null,
                    'format' => 'CUS-{Y}-{0000}',
                    'reset_frequency' => 'yearly',
                    'next_value' => 1,
                    'current_year' => $now->year,
                    'current_month' => $now->month,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }
}
