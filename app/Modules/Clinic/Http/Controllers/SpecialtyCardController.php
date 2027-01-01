<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Enums\MedicalTermCategory;
use App\Modules\Clinic\Http\Requests\SpecialtyCard\StoreSpecialtyFieldRequest;
use App\Modules\Clinic\Http\Requests\SpecialtyCard\UpdateSpecialtyFieldRequest;
use App\Modules\Clinic\Http\Resources\MedicalTermResource;
use App\Modules\Clinic\Http\Resources\SpecialtyFieldResource;
use App\Modules\Clinic\Models\MedicalTerm;
use App\Modules\Clinic\Models\Specialty;
use App\Modules\Clinic\Models\SpecialtyField;
use App\Modules\Clinic\Services\SpecialtyCardService;
use App\Modules\Clinic\Support\SpecialtyCardTemplates;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** كرت التخصص: أسئلته وقوائمه في رد واحد، فتعمل الشاشات دون طلب مع كل بحث. */
class SpecialtyCardController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly SpecialtyCardService $cardService
    ) {}

    public function show(Specialty $specialty): JsonResponse
    {
        $this->authorize('viewCard', $specialty);

        return $this->card($specialty);
    }

    public function templates(): JsonResponse
    {
        $this->authorize('viewAny', Specialty::class);

        return response()->json([
            'data' => collect(SpecialtyCardTemplates::all())
                ->map(fn (array $template, string $key): array => [
                    'key'    => $key,
                    'name'   => $template['name'],
                    'fields' => array_column($template['fields'], 'label'),
                ])
                ->values(),
        ]);
    }

    public function applyTemplate(Request $request, Specialty $specialty): JsonResponse
    {
        $this->authorize('update', $specialty);

        $validated = $request->validate(
            ['template' => ['required', 'string', Rule::in(array_keys(SpecialtyCardTemplates::all()))]],
            ['template.*' => 'اختر كرتاً جاهزاً من القائمة.']
        );

        $this->cardService->applyTemplate($specialty, $validated['template']);

        return $this->card($specialty, 'تمت إضافة الكرت الجاهز. راجع الأسئلة والقوائم.');
    }

    public function storeField(StoreSpecialtyFieldRequest $request, Specialty $specialty): JsonResponse
    {
        $this->authorize('update', $specialty);

        $specialty->fields()->create(
            $request->validated() + ['sort_order' => (int) $specialty->fields()->max('sort_order') + 1]
        );

        return $this->card($specialty, 'تمت إضافة السؤال.');
    }

    public function updateField(UpdateSpecialtyFieldRequest $request, SpecialtyField $field): JsonResponse
    {
        $this->authorize('update', $field->specialty);

        $field->update($request->validated());

        return $this->card($field->specialty, 'تم تعديل السؤال.');
    }

    public function destroyField(SpecialtyField $field): JsonResponse
    {
        $this->authorize('update', $field->specialty);

        $field->delete();

        return $this->card($field->specialty, 'حُذف السؤال من الكرت، وبقيت إجاباته في الزيارات السابقة.');
    }

    private function card(Specialty $specialty, ?string $message = null): JsonResponse
    {
        $lists = MedicalTerm::query()
            ->where(fn ($query) => $query->where('specialty_id', $specialty->id)->orWhereNull('specialty_id'))
            ->where('category', '!=', MedicalTermCategory::FIELD->value)
            ->mostUsed()
            ->get()
            ->groupBy(fn (MedicalTerm $term): string => $term->category->value);

        $fields = $specialty->fields()->ordered()->with(['terms' => fn ($query) => $query->mostUsed()])->get();

        return response()->json(array_filter([
            'message' => $message,
            'data'    => [
                'specialty_id' => $specialty->id,
                'fields'       => SpecialtyFieldResource::collection($fields),
                'complaint'    => MedicalTermResource::collection($lists->get('complaint', collect())),
                'diagnosis'    => MedicalTermResource::collection($lists->get('diagnosis', collect())),
                'chronic'      => MedicalTermResource::collection($lists->get('chronic', collect())),
                'alert'        => MedicalTermResource::collection($lists->get('alert', collect())),
            ],
        ]));
    }
}
