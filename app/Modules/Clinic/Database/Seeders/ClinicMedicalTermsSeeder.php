<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Database\Seeders;

use App\Modules\Clinic\Services\SpecialtyCardService;
use Illuminate\Database\Seeder;

/** قائمتا الأمراض المزمنة والحساسية. يمكن تكرار تشغيله: لا يكرر خياراً ولا يعيد ما حذفه المدير. */
class ClinicMedicalTermsSeeder extends Seeder
{
    public function run(SpecialtyCardService $cardService): void
    {
        $cardService->seedGeneralTerms();
    }
}

// للعملاء الحاليين بعد التحديث:
// php artisan db:seed --class="App\\Modules\\Clinic\\Database\\Seeders\\ClinicMedicalTermsSeeder"
