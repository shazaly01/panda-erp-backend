<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Contracts\PartySearchProviderInterface;
use App\Modules\Accounting\Enums\SubledgerType;
use App\Modules\Accounting\Services\AccountPartySearchService;
use App\Modules\Accounting\Services\Subledger\SubledgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AccountPartySearchController extends Controller
{
    public function __construct(
        protected AccountPartySearchService $searchService
    ) {}

    /**
     * البحث الموحد في الحسابات والأطراف المساعدة
     */
    public function search(Request $request): JsonResponse
    {
        $query = (string) $request->input('q', '');
        
        $typesInput = $request->input('types');
        $allowedTypes = [];

        if (is_array($typesInput)) {
            $allowedTypes = $typesInput;
        } elseif (is_string($typesInput) && !empty($typesInput)) {
            $allowedTypes = explode(',', $typesInput);
        }

        $limit = $request->integer('limit_per_type', 10);

        $context = (string) $request->input('context', PartySearchProviderInterface::CONTEXT_ANY);
        $supportedContexts = [
            PartySearchProviderInterface::CONTEXT_ANY,
            PartySearchProviderInterface::CONTEXT_RECEIPT,
            PartySearchProviderInterface::CONTEXT_PAYMENT,
            PartySearchProviderInterface::CONTEXT_JOURNAL,
            PartySearchProviderInterface::CONTEXT_STATEMENT,
        ];
        if (!in_array($context, $supportedContexts, true)) {
            $context = PartySearchProviderInterface::CONTEXT_ANY;
        }

        $results = $this->searchService->search($query, array_values(array_filter(array_map('trim', $allowedTypes))), $limit, $context);

        return response()->json([
            'data' => $results,
        ]);
    }

    /**
     * رصيد الطرف الحالي ومستنداته المفتوحة (لعرضها في السند والتخصيص عليها)
     */
    public function openDocuments(Request $request, SubledgerService $subledgerService): JsonResponse
    {
        $validated = $request->validate([
            'type'     => ['required', 'string', 'in:customer,supplier'],
            'party_id' => ['required', 'integer', 'exists:partners,id'],
        ]);

        $role = $validated['type'] === 'customer' ? SubledgerType::Receivable : SubledgerType::Payable;
        $partyId = (int) $validated['party_id'];

        return response()->json([
            'data' => [
                'balance'   => $subledgerService->balance($role, $partyId),
                'documents' => $subledgerService->openDocuments($role, $partyId),
            ],
        ]);
    }

    /**
     * جلب قائمة الأنواع المدعومة حالياً في البحث
     */
    public function types(): JsonResponse
    {
        return response()->json([
            'data' => $this->searchService->getAvailableTypes(),
        ]);
    }
}