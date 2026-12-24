<?php

namespace App\Modules\Accounting\Database\Factories;

use App\Modules\Accounting\Models\CostCenter;
use Illuminate\Database\Eloquent\Factories\Factory;

class CostCenterFactory extends Factory
{
    protected $model = CostCenter::class;

    public function definition(): array
    {
        return [
            'code' => $this->faker->unique()->numerify('CC-###'),
            'name' => $this->faker->city() . ' Branch',
            'is_active' => true,
            'parent_id' => null,
        ];
    }
}
