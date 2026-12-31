<?php

declare(strict_types=1);

namespace App\Modules\Loyalty\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * رقم العضوية متصل بلا تصفير سنوي لأنه يلازم العضو. التسلسل الموجود لا يُمس، فقد يكون العميل عدّل صيغته.
 */
class LoyaltySequenceSeeder extends Seeder
{
    public function run(): void
    {
        if (DB::table('sequences')->where('model', 'loy_member')->whereNull('branch_id')->exists()) {
            return;
        }

        DB::table('sequences')->insert([
            'model'           => 'loy_member',
            'branch_id'       => null,
            'format'          => 'LOY-{00000}',
            'reset_frequency' => 'never',
            'next_value'      => 1,
            'created_at'      => now(),
            'updated_at'      => now(),
        ]);
    }
}
