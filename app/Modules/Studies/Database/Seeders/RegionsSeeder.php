<?php

declare(strict_types=1);

namespace App\Modules\Studies\Database\Seeders;

use App\Modules\Studies\Models\Region;
use Illuminate\Database\Seeder;

/**
 * ولايات السودان، وكلها مغلقة حتى يفتح صاحب النظام ما يغطيه
 */
class RegionsSeeder extends Seeder
{
    private const NAMES = [
        'الخرطوم', 'الجزيرة', 'سنار', 'النيل الأبيض', 'النيل الأزرق', 'القضارف', 'كسلا', 'البحر الأحمر', 'نهر النيل',
        'الشمالية', 'شمال كردفان', 'جنوب كردفان', 'غرب كردفان', 'شمال دارفور', 'جنوب دارفور', 'غرب دارفور', 'وسط دارفور', 'شرق دارفور',
    ];

    public function run(): void
    {
        if (Region::withTrashed()->exists()) {
            return;
        }

        foreach (self::NAMES as $index => $name) {
            Region::create(['name' => $name, 'sort_order' => $index + 1]);
        }
    }
}
