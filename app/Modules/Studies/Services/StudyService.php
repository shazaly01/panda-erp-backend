<?php

declare(strict_types=1);

namespace App\Modules\Studies\Services;

use App\Modules\Studies\Enums\StudyStatus;
use App\Modules\Studies\Models\Study;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class StudyService
{
    private const FIELDS = [
        'name', 'category', 'summary', 'description', 'cycle_name', 'cycle_days', 'setup_days', 'reserve_percent', 'reviewed_by_name', 'reviewed_at', 'sort_order',
    ];

    public function __construct(
        protected StudyReadiness $readiness
    ) {}

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): Study
    {
        return DB::transaction(function () use ($data): Study {
            $study = Study::create(collect($data)->only(self::FIELDS)->all() + ['status' => StudyStatus::Draft, 'created_by' => Auth::id()]);
            $this->syncContent($study, $data);

            return $study->refresh();
        });
    }

    /**
     * المنشورة لا تُحفظ ناقصة، لأن الناس تقرؤها الآن
     *
     * @param array<string, mixed> $data
     */
    public function update(Study $study, array $data): Study
    {
        return DB::transaction(function () use ($study, $data): Study {
            $study = Study::query()->lockForUpdate()->findOrFail($study->id);
            $study->update(collect($data)->only(self::FIELDS)->all() + ['updated_by' => Auth::id()]);
            $this->syncContent($study, $data);
            $study = $study->refresh();

            $this->assertShowable($study, $study->status);

            return $study;
        });
    }

    public function changeStatus(Study $study, StudyStatus $status): Study
    {
        return DB::transaction(function () use ($study, $status): Study {
            $study = Study::query()->lockForUpdate()->findOrFail($study->id);
            $this->assertShowable($study, $status);

            $study->update([
                'status'       => $status,
                'published_at' => $status === StudyStatus::Published ? ($study->published_at ?? now()) : $study->published_at,
                'updated_by'   => Auth::id(),
            ]);

            return $study->refresh();
        });
    }

    /** لكل صورة اسم جديد، فتُحفظ على الهاتف دون أن تظهر القديمة بعد تغييرها */
    public function replacePhoto(Study $study, UploadedFile $photo): Study
    {
        $old = $study->image_path;
        $path = $photo->storeAs(Study::PHOTO_DIRECTORY, Str::uuid() . '.' . $photo->extension(), 'private');
        $study->update(['image_path' => $path, 'updated_by' => Auth::id()]);

        if ($old !== null) {
            Storage::disk('private')->delete($old);
        }

        return $study;
    }

    protected function assertShowable(Study $study, StudyStatus $status): void
    {
        $blockers = match ($status) {
            StudyStatus::Draft      => [],
            StudyStatus::ComingSoon => array_keys(array_filter([
                'اختر تصنيف الدراسة.' => $study->category === null,
                'اكتب ملخص الدراسة.' => blank($study->summary),
                'أضف صورة الدراسة.'  => blank($study->image_path),
            ])),
            StudyStatus::Published  => $this->readiness->check($study)['blockers'],
        };

        if ($blockers !== []) {
            throw ValidationException::withMessages(['study' => $blockers]);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function syncContent(Study $study, array $data): void
    {
        if (array_key_exists('region_ids', $data)) {
            $study->regions()->sync($data['region_ids']);
        }

        // الأحجام والخطوات والبنود وحدة واحدة: البند يشير إلى ترتيب خطوته وكمياته بترتيب الأحجام
        if (array_key_exists('items', $data)) {
            $sizeIds = $this->syncSizes($study, $data['sizes']);
            $this->replaceStepsAndItems($study, $data['steps'], $data['items'], $sizeIds);
        }

        foreach (['scenarios', 'risks'] as $relation) {
            if (array_key_exists($relation, $data)) {
                $study->{$relation}()->delete();
                $study->{$relation}()->createMany($relation === 'risks' ? $this->ordered($data[$relation]) : $data[$relation]);
            }
        }
    }

    /**
     * الحجم القائم يبقى برقمه لأن طلبات الناس مرتبطة به
     *
     * @param array<int, array<string, mixed>> $sizes
     * @return array<int, int>
     */
    protected function syncSizes(Study $study, array $sizes): array
    {
        $existing = $study->sizes()->get()->keyBy('id');
        $ids = [];

        foreach ($sizes as $index => $size) {
            $values = ['name' => $size['name'], 'sort_order' => $index];

            if (empty($size['id'])) {
                $ids[] = $study->sizes()->create($values)->id;

                continue;
            }

            $current = $existing->get($size['id']);
            if ($current === null || in_array($current->id, $ids, true)) {
                throw ValidationException::withMessages(["sizes.{$index}.id" => ['الحجم لا يتبع هذه الدراسة أو مكرر.']]);
            }
            $current->update($values);
            $ids[] = $current->id;
        }

        $study->sizes()->whereNotIn('id', $ids)->delete();

        return $ids;
    }

    /**
     * @param array<int, array<string, mixed>> $steps
     * @param array<int, array<string, mixed>> $items
     * @param array<int, int> $sizeIds
     */
    protected function replaceStepsAndItems(Study $study, array $steps, array $items, array $sizeIds): void
    {
        $study->items()->delete();
        $study->steps()->delete();

        $stepIds = $study->steps()->createMany($this->ordered($steps))->pluck('id')->all();
        $quantities = [];

        foreach (array_values($items) as $index => $item) {
            $studyItem = $study->items()->create([
                'item_id'         => $item['item_id'],
                'section'         => $item['section'],
                'step_id'         => isset($item['step']) ? $stepIds[$item['step']] : null,
                'upfront_percent' => $item['upfront_percent'] ?? 100,
                'note'            => $item['note'] ?? null,
                'sort_order'      => $index,
            ]);

            foreach ($sizeIds as $position => $sizeId) {
                $quantity = $item['quantities'][$position] ?? null;
                if ($quantity !== null) {
                    $quantities[] = ['size_id' => $sizeId, 'study_item_id' => $studyItem->id, 'quantity' => $quantity];
                }
            }
        }

        DB::table('std_study_quantities')->insert($quantities);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    protected function ordered(array $rows): array
    {
        return array_map(fn (array $row, int $index): array => $row + ['sort_order' => $index], array_values($rows), array_keys(array_values($rows)));
    }
}
