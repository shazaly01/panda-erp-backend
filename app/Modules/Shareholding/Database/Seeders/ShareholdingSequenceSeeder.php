<?php

declare(strict_types=1);

namespace App\Modules\Shareholding\Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * الترقيم متصل بلا تصفير سنوي لأن أرقام الأعضاء والشهادات تلازمهم مدى الحياة.
 * التسلسل الموجود لا يُمس، فقد يكون العميل عدّل صيغته.
 */
class ShareholdingSequenceSeeder extends Seeder
{
    public function run(): void
    {
        $formats = [
            'shr_member'       => 'MEM-{0000}',
            'shr_subscription' => 'SUB-{00000}',
            'shr_certificate'  => 'CRT-{00000}',
            'shr_request'      => 'MRQ-{0000}',
            'shr_distribution' => 'DST-{000}',
        ];

        foreach ($formats as $model => $format) {
            if (DB::table('sequences')->where('model', $model)->whereNull('branch_id')->exists()) {
                continue;
            }

            DB::table('sequences')->insert([
                'model'           => $model,
                'branch_id'       => null,
                'format'          => $format,
                'reset_frequency' => 'never',
                'next_value'      => 1,
                'created_at'      => now(),
                'updated_at'      => now(),
            ]);
        }
    }
}
