<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Database\Seeders;

use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClinicSequenceSeeder extends Seeder
{
    public function run(): void
    {
        $now = Carbon::now();

        $sequences = [
            [
                'model'           => 'clinic_patient_file',
                'branch_id'       => null,
                'format'          => 'PAT-{000000}',
                'reset_frequency' => 'never',
                'next_value'      => 1,
                'current_year'    => null,
                'current_month'   => null,
            ],
            [
                'model'           => 'clinic_visit_code',
                'branch_id'       => null,
                'format'          => 'VST-{YM}-{00000}',
                'reset_frequency' => 'monthly',
                'next_value'      => 1,
                'current_year'    => $now->year,
                'current_month'   => $now->month,
            ],
        ];

        foreach ($sequences as $seq) {
            $existing = DB::table('sequences')
                ->where('model', $seq['model'])
                ->whereNull('branch_id')
                ->first();

            $resolvedNextValue = $this->resolveNextValue($seq['model'], (int) $seq['next_value'], $now);

            if (! $existing) {
                $seq['next_value'] = $resolvedNextValue;
                DB::table('sequences')->insert(array_merge($seq, [
                    'created_at' => $now,
                    'updated_at' => $now,
                ]));
            } else {
                $updateData = [
                    'format'          => $seq['format'],
                    'reset_frequency' => $seq['reset_frequency'],
                    'updated_at'      => $now,
                ];

                if ($existing->current_year === null && $seq['current_year'] !== null) {
                    $updateData['current_year'] = $seq['current_year'];
                    $updateData['current_month'] = $seq['current_month'];
                }

                if ($resolvedNextValue > (int) $existing->next_value) {
                    $updateData['next_value'] = $resolvedNextValue;
                }

                DB::table('sequences')
                    ->where('id', $existing->id)
                    ->update($updateData);
            }
        }
    }

    private function resolveNextValue(string $model, int $fallbackValue, Carbon $now): int
    {
        $ym = $now->format('ym');

        $tableMap = [
            'clinic_patient_file' => [
                'table'  => 'clinic_patients',
                'column' => 'file_number',
                'prefix' => 'PAT-',
            ],
            'clinic_visit_code' => [
                'table'  => 'clinic_visits',
                'column' => 'visit_code',
                'prefix' => "VST-{$ym}-",
            ],
        ];

        if (! isset($tableMap[$model])) {
            return $fallbackValue;
        }

        $config = $tableMap[$model];

        if (! Schema::hasTable($config['table'])) {
            return $fallbackValue;
        }

        $maxExisting = DB::table($config['table'])
            ->where($config['column'], 'like', $config['prefix'] . '%')
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX({$config['column']}, '-', -1) AS UNSIGNED)) as max_val")
            ->value('max_val');

        return $maxExisting ? ((int) $maxExisting + 1) : $fallbackValue;
    }
}