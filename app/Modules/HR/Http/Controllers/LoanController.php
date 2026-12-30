<?php

declare(strict_types=1);

namespace App\Modules\HR\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HR\Http\Requests\Loan\DisburseLoanRequest;
use App\Modules\HR\Http\Requests\Loan\StoreLoanRequest;
use App\Modules\HR\Http\Requests\Loan\UpdateLoanRequest;
use App\Modules\HR\Http\Resources\LoanResource;
use App\Modules\HR\Models\Loan;
use App\Modules\HR\Services\LoanService;
use App\Modules\HR\Support\RequestedEmployee;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Auth;

class LoanController extends Controller
{
    public function __construct(private readonly LoanService $loanService)
    {
        $this->authorizeResource(Loan::class, 'loan');
    }

    /**
     * عرض قائمة السلف مع دعم البحث والفلترة وتفاصيل السند وتقدم الأقساط
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = Auth::user();
        $query = Loan::with([
            'employee:id,full_name,employee_number',
            'approver:id,full_name,username',
            'voucher:id,number',
            'installments:id,loan_id,amount,due_month,status,payroll_batch_id',
        ]);

        // منطق الخدمة الذاتية (ESS): إذا لم يكن لديه صلاحية العرض العام يرى سلفه الشخصية فقط
        if ($user->cannot('viewAll', Loan::class)) {
            $query->where('employee_id', $user->employee_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('employee_id')) {
            $query->where('employee_id', (int) $request->input('employee_id'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            if ($search !== '') {
                $query->where(function ($q) use ($search): void {
                    $q->where('reason', 'like', "%{$search}%")
                        ->orWhereHas('employee', function ($empQ) use ($search): void {
                            $empQ->where('full_name', 'like', "%{$search}%")
                                ->orWhere('employee_number', 'like', "%{$search}%");
                        })
                        ->orWhereHas('voucher', function ($vQ) use ($search): void {
                            $vQ->where('number', 'like', "%{$search}%");
                        });
                });
            }
        }

        return LoanResource::collection($query->latest()->paginate((int) $request->input('per_page', 15)));
    }

    /**
     * إنشاء طلب سلفة جديد
     */
    public function store(StoreLoanRequest $request): LoanResource
    {
        $data = $request->validated();
        $user = $request->user();
        $data['employee_id'] = RequestedEmployee::resolve($user, $data['employee_id'] ?? null, $user->can('hr.loans.manage'))->id;

        $loan = Loan::create($data)->refresh();

        return new LoanResource($loan->load(['employee:id,full_name,employee_number', 'installments']));
    }

    /**
     * عرض سلفة محددة مع جدول الأقساط وأرقام المسيرات وسند الصرف
     */
    public function show(Loan $loan): LoanResource
    {
        return new LoanResource(
            $loan->load([
                'employee:id,full_name,employee_number',
                'approver:id,full_name,username',
                'voucher:id,number',
                'installments.payrollBatch:id,number',
            ])
        );
    }

    /**
     * تعديل بيانات السلفة (مسموح فقط والطلب معلق)
     */
    public function update(UpdateLoanRequest $request, Loan $loan): LoanResource
    {
        $loan = $this->loanService->updatePending($loan, $request->validated());

        return new LoanResource($loan->load(['employee:id,full_name,employee_number', 'installments']));
    }

    /**
     * إلغاء السلفة
     */
    public function destroy(Loan $loan): JsonResponse
    {
        $this->loanService->withdraw($loan);

        return response()->json(['message' => 'تم إلغاء طلب السلفة بنجاح.'], 200);
    }

    /**
     * [عملية إدارية]: اعتماد السلفة وتوليد الأقساط آلياً
     */
    public function approve(Loan $loan): JsonResponse
    {
        $this->authorize('approve', $loan);

        try {
            $this->loanService->approveLoan($loan, (int) Auth::id());

            return response()->json([
                'message' => 'تم اعتماد السلفة وتوليد جدول الأقساط بنجاح.',
                'data'    => new LoanResource(
                    $loan->fresh([
                        'employee:id,full_name,employee_number',
                        'approver:id,full_name,username',
                        'voucher:id,number',
                        'installments.payrollBatch:id,number',
                    ])
                ),
            ], 200);
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        }
    }

    /**
     * [عملية إدارية]: رفض طلب السلفة المعلق
     */
    public function reject(Loan $loan): JsonResponse
    {
        $this->authorize('approve', $loan);

        try {
            $this->loanService->rejectLoan($loan, (int) Auth::id());

            return response()->json([
                'message' => 'تم رفض طلب السلفة.',
                'data'    => new LoanResource(
                    $loan->fresh([
                        'employee:id,full_name,employee_number',
                        'approver:id,full_name,username',
                        'installments',
                    ])
                ),
            ], 200);
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        }
    }

    /**
     * [عملية مالية]: صرف السلفة للموظف من الخزينة/البنك (بتوليد سند صرف مرحّل تلقائياً) أو ربطها بسند قائم
     */
    public function markAsPaid(DisburseLoanRequest $request, Loan $loan): JsonResponse
    {
        $this->authorize('approve', $loan);

        try {
            $this->loanService->markAsPaid($loan, $request->validated());

            return response()->json([
                'message' => 'تم صرف السلفة للموظف وترحيل سند الصرف المحاسبي بنجاح.',
                'data'    => new LoanResource(
                    $loan->fresh([
                        'employee:id,full_name,employee_number',
                        'approver:id,full_name,username',
                        'voucher:id,number',
                        'installments.payrollBatch:id,number',
                    ])
                ),
            ], 200);
        } catch (Exception $e) {
            return response()->json(['message' => $e->getMessage(), 'error' => $e->getMessage()], 422);
        }
    }
}
