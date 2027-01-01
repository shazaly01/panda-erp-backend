<?php

declare(strict_types=1);

use App\Modules\Clinic\Http\Controllers\ClinicDashboardController;
use App\Modules\Clinic\Http\Controllers\ClinicShiftController;
use App\Modules\Clinic\Http\Controllers\ClinicStaffAuthController;
use App\Modules\Clinic\Http\Controllers\DoctorController;
use App\Modules\Clinic\Http\Controllers\DoctorPhotoController;
use App\Modules\Clinic\Http\Controllers\DoctorScheduleController;
use App\Modules\Clinic\Http\Controllers\MedicalCenterController;
use App\Modules\Clinic\Http\Controllers\MedicalRecordController;
use App\Modules\Clinic\Http\Controllers\MedicalTermController;
use App\Modules\Clinic\Http\Controllers\PatientAuthController;
use App\Modules\Clinic\Http\Controllers\PatientCatalogController;
use App\Modules\Clinic\Http\Controllers\PatientController;
use App\Modules\Clinic\Http\Controllers\PatientDeviceController;
use App\Modules\Clinic\Http\Controllers\PatientLinkRequestController;
use App\Modules\Clinic\Http\Controllers\PatientVisitController;
use App\Modules\Clinic\Http\Controllers\SpecialtyCardController;
use App\Modules\Clinic\Http\Controllers\SpecialtyController;
use App\Modules\Clinic\Http\Controllers\VisitController;
use App\Modules\Clinic\Http\Middleware\EnsurePatientAppEnabled;
use Illuminate\Support\Facades\Route;

// =========================================================================
// أولاً: مسارات تطبيق المرضى (معزولة تحت بادئة clinic/patient)
// =========================================================================
Route::prefix('clinic/patient')->middleware(EnsurePatientAppEnabled::class)->group(function (): void {

    // 1. دخول المريض برقم الهاتف ورمز التحقق (مسارات عامة)
    // حد الـ IP واسع لأن شبكات الهاتف تجمع مشتركين كثيرين خلف عنوان واحد، والحد الدقيق لكل رقم داخل PatientOtpService
    Route::prefix('auth')->group(function (): void {
        Route::post('otp/request', [PatientAuthController::class, 'requestOtp'])->middleware('throttle:30,10,clinic-otp-request');
        Route::post('otp/verify', [PatientAuthController::class, 'verifyOtp'])->middleware('throttle:60,10,clinic-otp-verify');
        Route::post('complete-profile', [PatientAuthController::class, 'completeProfile'])->middleware('throttle:30,10,clinic-complete-profile');
    });

    // 2. تصفح عام قبل تسجيل الدخول
    Route::prefix('catalog')->middleware('throttle:300,1,clinic-catalog')->group(function (): void {
        Route::get('specialties', [PatientCatalogController::class, 'specialties']);
        Route::get('centers', [PatientCatalogController::class, 'centers']);
        Route::get('doctors', [PatientCatalogController::class, 'doctors']);
        Route::get('doctors/{doctor}', [PatientCatalogController::class, 'doctor'])->whereNumber('doctor');
        Route::get('doctors/{doctor}/availability', [PatientCatalogController::class, 'availability'])->whereNumber('doctor');
    });

    // 3. مسارات المريض المحمية (مقصورة حصراً على توكنات PatientAccount)
    Route::middleware('auth:sanctum')->group(function (): void {

        // الجلسة والبيانات الشخصية
        Route::get('auth/me', [PatientAuthController::class, 'me']);
        Route::post('auth/logout', [PatientAuthController::class, 'logout']);
        Route::delete('auth/account', [PatientAuthController::class, 'destroy']);
        Route::post('devices', [PatientDeviceController::class, 'store']);

        // استعراض المراكز الصحية والتخصصات والأطباء وجداول الدوام
        Route::get('centers', [MedicalCenterController::class, 'index']);
        Route::get('centers/{medical_center}', [MedicalCenterController::class, 'show']);
        Route::get('specialties', [SpecialtyController::class, 'index']);
        Route::get('specialties/{specialty}', [SpecialtyController::class, 'show']);
        Route::get('doctors', [DoctorController::class, 'index']);
        Route::get('doctors/{doctor}', [DoctorController::class, 'show']);
        Route::get('schedules', [DoctorScheduleController::class, 'index']);

        // ملفات المريض وأفراد الأسرة والسجل المرضي
        Route::get('profiles', [PatientController::class, 'index']);
        Route::post('profiles', [PatientController::class, 'store']);
        Route::get('profiles/{patient}', [PatientController::class, 'show']);
        Route::get('profiles/{patient}/history', [PatientController::class, 'history']);
        Route::match(['put', 'patch'], 'profiles/{patient}', [PatientController::class, 'update']);

        // حجوزات وزيارات المريض
        Route::get('visits', [VisitController::class, 'index']);
        Route::post('visits', [PatientVisitController::class, 'store']);
        Route::get('visits/{visit}', [VisitController::class, 'show']);
        Route::get('visits/{visit}/live', [PatientVisitController::class, 'live']);
        Route::post('visits/{visit}/confirm', [VisitController::class, 'confirm']);
        Route::post('visits/{visit}/cancel', [PatientVisitController::class, 'cancel']);

        // الأرشيف الطبي ورفع النتائج
        Route::get('medical-records', [MedicalRecordController::class, 'index']);
        Route::post('medical-records', [MedicalRecordController::class, 'store']);
        Route::get('medical-records/{medicalRecord}', [MedicalRecordController::class, 'show']);
        Route::get('medical-records/{medicalRecord}/preview', [MedicalRecordController::class, 'preview']);
        Route::get('medical-records/{medicalRecord}/download', [MedicalRecordController::class, 'download']);
        Route::delete('medical-records/{medicalRecord}', [MedicalRecordController::class, 'destroy']);
    });
});

// =========================================================================
// ثانياً: مسارات الطاقم الطبي والإداري (ERP / Web & Staff Devices)
// =========================================================================
Route::prefix('clinic')->group(function (): void {

    // 1. تسجيل دخول الطاقم (عام)
    Route::post('auth/login', [ClinicStaffAuthController::class, 'login']);

    // صورة الطبيب: عامة للتطبيق ولوحة التحكم
    Route::get('doctor-photos/{file}', [DoctorPhotoController::class, 'show'])
        ->where('file', '[A-Za-z0-9-]+\.(png|webp)');

    // 2. مسارات الطاقم المحمية (مقصورة حصراً على توكنات User)
    Route::middleware('auth:sanctum')->group(function (): void {

        // لوحة التحكم والإحصائيات اليومية
        Route::get('dashboard', [ClinicDashboardController::class, 'index']);

        // الجلسة وإدارة تعدد الأجهزة
        Route::get('auth/me', [ClinicStaffAuthController::class, 'me']);
        Route::get('auth/devices', [ClinicStaffAuthController::class, 'devices']);
        Route::delete('auth/devices/{tokenId}', [ClinicStaffAuthController::class, 'revokeDevice'])
            ->whereNumber('tokenId');
        Route::post('auth/logout', [ClinicStaffAuthController::class, 'logout']);

        // المراكز الصحية وإسناد الطاقم
        Route::post('centers/{medical_center}/staff', [MedicalCenterController::class, 'syncStaff']);
        Route::apiResource('centers', MedicalCenterController::class)
            ->parameters(['centers' => 'medical_center']);

        // التخصصات الطبية
        Route::apiResource('specialties', SpecialtyController::class)
            ->parameters(['specialties' => 'specialty']);

        // كرت التخصص: أسئلته وقوائم خياراته
        Route::get('specialty-card-templates', [SpecialtyCardController::class, 'templates']);
        Route::get('specialties/{specialty}/card', [SpecialtyCardController::class, 'show']);
        Route::post('specialties/{specialty}/card/template', [SpecialtyCardController::class, 'applyTemplate']);
        Route::post('specialties/{specialty}/fields', [SpecialtyCardController::class, 'storeField']);
        Route::put('specialty-fields/{field}', [SpecialtyCardController::class, 'updateField']);
        Route::delete('specialty-fields/{field}', [SpecialtyCardController::class, 'destroyField']);
        Route::apiResource('medical-terms', MedicalTermController::class)
            ->only(['store', 'update', 'destroy'])
            ->parameters(['medical-terms' => 'term']);

        // الأطباء
        Route::get('doctors/{doctor}/availability', [DoctorController::class, 'availability']);
        Route::post('doctors/{doctor}/photo', [DoctorPhotoController::class, 'store']);
        Route::delete('doctors/{doctor}/photo', [DoctorPhotoController::class, 'destroy']);
        Route::apiResource('doctors', DoctorController::class)
            ->parameters(['doctors' => 'doctor']);

        // جداول دوام الأطباء
        Route::apiResource('schedules', DoctorScheduleController::class)
            ->parameters(['schedules' => 'doctorSchedule']);

        // ملفات المرضى والتاريخ المرضي الشامل
        Route::get('patients/{patient}/history', [PatientController::class, 'history']);
        Route::get('patient-link-requests', [PatientLinkRequestController::class, 'index']);
        Route::post('patient-link-requests/{linkRequest}/approve', [PatientLinkRequestController::class, 'approve']);
        Route::post('patient-link-requests/{linkRequest}/reject', [PatientLinkRequestController::class, 'reject']);
        Route::apiResource('patients', PatientController::class)
            ->parameters(['patients' => 'patient']);

        // ورديات العيادات اليومية
        Route::post('shifts/{clinicShift}/open', [ClinicShiftController::class, 'open']);
        Route::post('shifts/{clinicShift}/pause', [ClinicShiftController::class, 'pause']);
        Route::post('shifts/{clinicShift}/next', [ClinicShiftController::class, 'next']);
        Route::post('shifts/{clinicShift}/close', [ClinicShiftController::class, 'close']);
        Route::apiResource('shifts', ClinicShiftController::class)
            ->except(['destroy'])
            ->parameters(['shifts' => 'clinicShift']);

        // الحجوزات وطابور الزيارات
        Route::post('visits/{visit}/confirm', [VisitController::class, 'confirm']);
        Route::post('visits/{visit}/move', [VisitController::class, 'move']);
        Route::post('visits/{visit}/check-in', [VisitController::class, 'checkIn']);
        Route::post('visits/{visit}/call-next', [VisitController::class, 'callNext']);
        Route::post('visits/{visit}/send-to-lab', [VisitController::class, 'sendToLab']);
        Route::post('visits/{visit}/ready-for-review', [VisitController::class, 'readyForReview']);
        Route::post('visits/{visit}/skip-late', [VisitController::class, 'skipLate']);
        Route::post('visits/{visit}/complete', [VisitController::class, 'complete']);
        Route::post('visits/{visit}/cancel', [VisitController::class, 'cancel']);
        Route::post('visits/{visit}/reorder', [VisitController::class, 'reorder']);
        Route::apiResource('visits', VisitController::class)
            ->except(['destroy'])
            ->parameters(['visits' => 'visit']);

        // الأرشيف الطبي والنتائج
        Route::post('medical-records/{medicalRecord}/verify', [MedicalRecordController::class, 'verify']);
        Route::get('medical-records/{medicalRecord}/preview', [MedicalRecordController::class, 'preview']);
        Route::get('medical-records/{medicalRecord}/download', [MedicalRecordController::class, 'download']);
        Route::apiResource('medical-records', MedicalRecordController::class)
            ->except(['update'])
            ->parameters(['medical-records' => 'medicalRecord']);
    });
});