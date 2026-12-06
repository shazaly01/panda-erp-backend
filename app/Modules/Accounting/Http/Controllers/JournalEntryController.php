<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\DTO\JournalEntryDetailDto;
use App\Modules\Accounting\DTO\JournalEntryDto;
use App\Modules\Accounting\Enums\EntrySource;
use App\Modules\Accounting\Enums\EntryStatus;
use App\Modules\Accounting\Http\Requests\StoreJournalEntryRequest;
use App\Modules\Accounting\Http\Requests\UpdateJournalEntryRequest;
use App\Modules\Accounting\Http\Resources\JournalEntryResource;
use App\Modules\Accounting\Models\JournalEntry;
use App\Modules\Accounting\Services\JournalEntryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class JournalEntryController extends Controller
{
    public function __construct(
        protected JournalEntryService $service
    ) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', JournalEntry::class);

        $query = JournalEntry::query()
            ->with(['details', 'creator']);

        // 1. البحث السريع (رقم القيد، البيان العام، البيان الفرعي، كود أو اسم الحساب)
        $rawSearch = $request->query('search');
        $search = is_scalar($rawSearch) ? trim((string) $rawSearch) : '';
        if ($search !== '') {
            $cleanNumberSearch = ltrim($search, '#');

            $query->where(function ($q) use ($search, $cleanNumberSearch) {
                $q->where('entry_number', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");

                if ($cleanNumberSearch !== '' && $cleanNumberSearch !== $search) {
                    $q->orWhere('entry_number', 'like', "%{$cleanNumberSearch}%");
                }

                $q->orWhereHas('details', function ($detailQuery) use ($search) {
                    $detailQuery->where('description', 'like', "%{$search}%")
                        ->orWhereHas('account', function ($accountQuery) use ($search) {
                            $accountQuery->where('name', 'like', "%{$search}%")
                                ->orWhere('code', 'like', "%{$search}%");
                        });
                });
            });
        }

        // 2. فلتر حالة القيد (مسودة / مُرحل)
        $rawStatus = $request->query('status');
        $status = is_scalar($rawStatus) ? trim((string) $rawStatus) : '';
        if ($status !== '' && ($statusEnum = EntryStatus::tryFrom($status)) !== null) {
            $query->where('status', $statusEnum->value);
        }

        // 3. فلتر مصدر القيد (سند صرف، سند قبض، قيد يدوي، مبيعات، مشتريات، إلخ)
        $rawSource = $request->query('source');
        $source = is_scalar($rawSource) ? trim((string) $rawSource) : '';
        if ($source !== '' && ($sourceEnum = EntrySource::tryFrom($source)) !== null) {
            $query->where('source', $sourceEnum->value);
        }

        // 4. فلتر النطاق الزمني (من تاريخ / إلى تاريخ)
        $rawStartDate = $request->query('start_date');
        $startDate = is_scalar($rawStartDate) ? trim((string) $rawStartDate) : '';
        if ($startDate !== '') {
            $query->whereDate('date', '>=', $startDate);
        }

        $rawEndDate = $request->query('end_date');
        $endDate = is_scalar($rawEndDate) ? trim((string) $rawEndDate) : '';
        if ($endDate !== '') {
            $query->whereDate('date', '<=', $endDate);
        }

        $rawPerPage = $request->query('per_page', 20);
        $perPage = is_numeric($rawPerPage) ? (int) $rawPerPage : 20;
        if ($perPage < 1 || $perPage > 100) {
            $perPage = 20;
        }

        $entries = $query
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($perPage);

        return JournalEntryResource::collection($entries);
    }

    public function show(JournalEntry $journalEntry)
    {
        $this->authorize('view', $journalEntry);

        // تحميل العلاقات لعرض الأسماء
        $journalEntry->load(['details.account', 'details.costCenter', 'creator']);

        return new JournalEntryResource($journalEntry);
    }

    /**
     * إنشاء قيد جديد
     */
    public function store(StoreJournalEntryRequest $request, JournalEntryService $service): JsonResponse
    {
        // 1. تحويل مصفوفة التفاصيل إلى كائنات DTO
        $detailsDto = collect($request->details)->map(function ($item) {
            return new JournalEntryDetailDto(
                account_id:     $item['account_id'],
                debit:          (float) $item['debit'],
                credit:         (float) $item['credit'],
                cost_center_id: $item['cost_center_id'] ?? null,

                // [تم التصحيح]: استخدام description ليتطابق مع الـ Request والـ DTO
                description:    $item['description'] ?? null,

                // (اختياري) إذا كنت ترسل هذه البيانات من الفرونت إند
                party_type:     $item['party_type'] ?? null,
                party_id:       isset($item['party_id']) ? (string) $item['party_id'] : null
            );
        })->toArray();

        // 2. إنشاء الـ DTO الرئيسي
        $dto = new JournalEntryDto(
            date:        $request->date,
            description: $request->description,
            details:     $detailsDto,
            // أضفنا العملة هنا للتأكد من تمريرها
            currency_id: $request->currency_id ?? null
        );

        // 3. التنفيذ
        $entry = $service->createEntry($dto);

        return response()->json([
            'message' => 'تم إنشاء القيد بنجاح',
            'data'    => new JournalEntryResource($entry),
        ], 201);
    }

    /**
     * ترحيل القيد
     */
    public function post(JournalEntry $journalEntry, JournalEntryService $service): JsonResponse
    {
        // التحقق من الصلاحية (يمكنك نقلها لـ Policy لاحقاً)
        // $this->authorize('post', $journalEntry);

        $postedEntry = $service->postEntry($journalEntry);

        return response()->json([
            'message' => 'تم ترحيل القيد بنجاح',
            'data'    => new JournalEntryResource($postedEntry),
        ]);
    }

    public function update(UpdateJournalEntryRequest $request, JournalEntry $journalEntry, JournalEntryService $service)
    {
        // تحويل البيانات إلى DTO (نفس منطق store تماماً)
        $detailsDto = collect($request->details)->map(function ($item) {
            return new JournalEntryDetailDto(
                account_id:     $item['account_id'],
                debit:          (float) $item['debit'],
                credit:         (float) $item['credit'],
                cost_center_id: $item['cost_center_id'] ?? null,
                description:    $item['description'] ?? null,
                party_type:     $item['party_type'] ?? null,
                party_id:       isset($item['party_id']) ? (string) $item['party_id'] : null
            );
        })->toArray();

        $dto = new JournalEntryDto(
            date:        $request->date,
            description: $request->description,
            details:     $detailsDto,
            currency_id: $request->currency_id ?? null
        );

        $updatedEntry = $service->updateEntry($journalEntry, $dto);

        return response()->json([
            'message' => 'تم تحديث القيد بنجاح',
            'data'    => new JournalEntryResource($updatedEntry),
        ]);
    }

    public function destroy(JournalEntry $journalEntry)
    {
        $this->authorize('delete', $journalEntry);
        $this->service->deleteEntry($journalEntry);

        return response()->json([
            'message' => 'تم حذف القيد بنجاح',
        ]);
    }
}