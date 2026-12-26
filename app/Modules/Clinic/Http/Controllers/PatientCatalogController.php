<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Resources\Catalog\CatalogCenterResource;
use App\Modules\Clinic\Http\Resources\Catalog\CatalogDoctorResource;
use App\Modules\Clinic\Http\Resources\Catalog\CatalogSpecialtyResource;
use App\Modules\Clinic\Models\Doctor;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\Specialty;
use App\Modules\Clinic\Services\DoctorAvailabilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;

/**
 * تصفح عام قبل تسجيل الدخول: يعرض النشط فقط وبحقول عامة محددة.
 */
class PatientCatalogController extends Controller
{
    /** حروف يكتبها الناس بأكثر من شكل: «فاطمه» و«فاطمة»، «اطفال» و«أطفال». */
    private const LETTER_FORMS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ؤ' => 'و', 'ئ' => 'ي', 'ى' => 'ي', 'ة' => 'ه'];

    public function __construct(
        private readonly DoctorAvailabilityService $availability
    ) {}

    public function specialties(): AnonymousResourceCollection
    {
        return CatalogSpecialtyResource::collection(
            Specialty::active()->whereHas('doctors', fn ($query) => $query->where('is_active', true))->ordered()->get()
        );
    }

    public function centers(): AnonymousResourceCollection
    {
        return CatalogCenterResource::collection(MedicalCenter::active()->orderBy('name')->get());
    }

    public function doctors(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'specialty_id'      => ['nullable', 'integer'],
            'medical_center_id' => ['nullable', 'integer'],
            'search'            => ['nullable', 'string', 'max:100'],
        ]);

        $centerId = $request->filled('medical_center_id') ? $request->integer('medical_center_id') : null;
        $query = $this->visibleDoctors($centerId);

        if ($request->filled('specialty_id')) {
            $query->where('specialty_id', $request->integer('specialty_id'));
        }

        if ($request->filled('search')) {
            $term = '%' . addcslashes($this->unifyLetters(trim((string) $request->input('search'))), '%_\\') . '%';
            $query->where(fn (Builder $q) => $q
                ->whereHas('user', fn ($user) => $this->whereLikeUnified($user, 'full_name', $term))
                ->orWhereHas('specialty', fn ($specialty) => $this->whereLikeUnified($specialty, 'name', $term))
                ->orWhereHas('medicalCenters', fn ($center) => $this->whereLikeUnified($this->onlyActiveCenters($center), 'clinic_centers.name', $term)));
        }

        $doctors = $query->orderBy('id')->paginate(min(max($request->integer('per_page', 15), 1), 50));
        $this->attachNextAvailable($doctors->getCollection(), $centerId);

        return CatalogDoctorResource::collection($doctors);
    }

    public function doctor(int $doctor): CatalogDoctorResource
    {
        $model = $this->visibleDoctors()->findOrFail($doctor);
        $this->attachNextAvailable(collect([$model]));

        return new CatalogDoctorResource($model);
    }

    public function availability(Request $request, int $doctor): JsonResponse
    {
        $request->validate(['medical_center_id' => ['nullable', 'integer']]);

        $model = $this->visibleDoctors()->findOrFail($doctor);
        $slots = $this->availability->slotsFor(
            new \Illuminate\Database\Eloquent\Collection([$model]),
            $request->filled('medical_center_id') ? $request->integer('medical_center_id') : null
        );

        return response()->json(['data' => $slots->get($model->id, collect())->values()]);
    }

    /** تُوحَّد أشكال الحروف في نص البحث والعمود معاً. */
    private function whereLikeUnified($query, string $column, string $term)
    {
        $expression = $query->getQuery()->getGrammar()->wrap($column);
        $bindings = [];

        foreach (self::LETTER_FORMS as $form => $plain) {
            $expression = "REPLACE({$expression}, ?, ?)";
            array_push($bindings, $form, $plain);
        }

        return $query->whereRaw("{$expression} LIKE ?", [...$bindings, $term]);
    }

    private function unifyLetters(string $text): string
    {
        return strtr($text, self::LETTER_FORMS);
    }

    private function visibleDoctors(?int $centerId = null): Builder
    {
        return Doctor::active()
            ->whereHas('specialty', fn ($query) => $query->where('is_active', true))
            ->whereHas('medicalCenters', function ($query) use ($centerId): void {
                $this->onlyActiveCenters($query);

                if ($centerId !== null) {
                    $query->where('clinic_centers.id', $centerId);
                }
            })
            ->with([
                'user',
                'specialty',
                'medicalCenters' => fn ($query) => $this->onlyActiveCenters($query),
            ]);
    }

    private function onlyActiveCenters($query)
    {
        return $query->where('clinic_centers.is_active', true)->where('clinic_center_doctor.is_active', true);
    }

    private function attachNextAvailable(Collection $doctors, ?int $centerId = null): void
    {
        $slots = $this->availability->slotsFor(new \Illuminate\Database\Eloquent\Collection($doctors->all()), $centerId);

        $doctors->each(fn (Doctor $doctor) => $doctor->setAttribute(
            'next_available',
            $slots->get($doctor->id, collect())->firstWhere('status', 'available')
        ));
    }
}
