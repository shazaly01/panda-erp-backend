<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Database\Seeders;

use Illuminate\Database\Seeder;

class ClinicDatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            ClinicPermissionsSeeder::class,
            ClinicRolesSeeder::class,
            ClinicSequenceSeeder::class,
            ClinicMedicalTermsSeeder::class,
        ]);
    }
}

//تشغيل السيدر فى حالة المراكز الصحية فقط  كنظام اى ار بى
//php artisan db:seed --class="App\\Modules\\Clinic\\Database\\Seeders\\ClinicDatabaseSeeder"