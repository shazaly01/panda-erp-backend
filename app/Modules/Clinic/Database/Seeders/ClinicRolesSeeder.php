<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Database\Seeders;

use App\Models\Permission;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class ClinicRolesSeeder extends Seeder
{
    public function run(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $guardName = 'api';

        $allClinicPermissions = Permission::where('guard_name', $guardName)
            ->where('module', 'clinic')
            ->pluck('name')
            ->all();

        // 1. مدير العيادات / المركز الصحي
        $clinicAdmin = Role::updateOrCreate(
            ['name' => 'Clinic Admin', 'guard_name' => $guardName]
        );
        $clinicAdmin->syncPermissions($allClinicPermissions);

        // 2. الطبيب المعالج
        $doctorPermissions = [
            'clinic.centers.view',
            'clinic.specialties.view',
            'clinic.doctors.view',
            'clinic.schedules.view',
            'clinic.patients.view',
            'clinic.patients.update',
            'clinic.shifts.view',
            'clinic.visits.view',
            'clinic.visits.update',
            'clinic.visits.call_next',
            'clinic.visits.send_to_lab',
            'clinic.visits.complete',
            'clinic.medical_records.view',
            'clinic.medical_records.create',
            'clinic.medical_records.verify',
            'clinic.medical_records.download',
        ];
        $doctorRole = Role::updateOrCreate(
            ['name' => 'Doctor', 'guard_name' => $guardName]
        );
        $doctorRole->syncPermissions(
            Permission::where('guard_name', $guardName)->whereIn('name', $doctorPermissions)->get()
        );

        // 3. موظف الاستقبال
        $receptionPermissions = [
            'clinic.centers.view',
            'clinic.specialties.view',
            'clinic.doctors.view',
            'clinic.schedules.view',
            'clinic.patients.view',
            'clinic.patients.create',
            'clinic.patients.update',
            'clinic.shifts.view',
            'clinic.shifts.create',
            'clinic.shifts.open',
            'clinic.shifts.close',
            'clinic.visits.view',
            'clinic.visits.create',
            'clinic.visits.update',
            'clinic.visits.cancel',
            'clinic.visits.check_in',
            // الدور يعمل بالاستقبال وحده حتى إن لم يستخدم الطبيب النظام
            'clinic.visits.call_next',
            'clinic.visits.send_to_lab',
            'clinic.visits.complete',
            'clinic.medical_records.view',
            'clinic.medical_records.create',
            'clinic.medical_records.download',
        ];
        $receptionRole = Role::updateOrCreate(
            ['name' => 'Receptionist', 'guard_name' => $guardName]
        );
        $receptionRole->syncPermissions(
            Permission::where('guard_name', $guardName)->whereIn('name', $receptionPermissions)->get()
        );

        // 4. فني المعمل / الأشعة
        $labPermissions = [
            'clinic.centers.view',
            'clinic.patients.view',
            'clinic.visits.view',
            'clinic.medical_records.view',
            'clinic.medical_records.create',
            'clinic.medical_records.download',
        ];
        $labRole = Role::updateOrCreate(
            ['name' => 'Lab Tech', 'guard_name' => $guardName]
        );
        $labRole->syncPermissions(
            Permission::where('guard_name', $guardName)->whereIn('name', $labPermissions)->get()
        );
    }
}