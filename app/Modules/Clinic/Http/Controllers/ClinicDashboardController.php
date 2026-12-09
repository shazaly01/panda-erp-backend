<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Clinic\Enums\ShiftStatus;
use App\Modules\Clinic\Enums\VerificationStatus;
use App\Modules\Clinic\Enums\VisitStatus;
use App\Modules\Clinic\Models\ClinicShift;
use App\Modules\Clinic\Models\MedicalCenter;
use App\Modules\Clinic\Models\MedicalRecord;
use App\Modules\Clinic\Models\Visit;
use App\Modules\Clinic\Support\ClinicCenterScope;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ClinicDashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless(
            ClinicCenterScope::hasClinicAccess($user),
            403,
            'ليس لديك صلاحية الوصول إلى لوحة تحكم العيادات.'
        );

        $date = $request->filled('date')
            ? Carbon::parse((string) $request->input('date'))->toDateString()
            : now()->toDateString();

        $accessibleCenters = ClinicCenterScope::accessibleCenters($user, ['id', 'code', 'name']);
        $accessibleCenterIds = $accessibleCenters->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $selectedCenterId = $request->filled('medical_center_id')
            ? $request->integer('medical_center_id')
            : null;

        if ($selectedCenterId !== null) {
            abort_unless(
                in_array($selectedCenterId, $accessibleCenterIds, true),
                403,
                'ليس لديك صلاحية الاطلاع على بيانات هذا المركز الصحي.'
            );
            $targetCenterIds = [$selectedCenterId];
        } else {
            $targetCenterIds = $accessibleCenterIds;
        }

        if (empty($targetCenterIds)) {
            return response()->json([
                'date'               => $date,
                'medical_center_id'  => $selectedCenterId,
                'accessible_centers' => [],
                'shifts'             => $this->emptyShiftsSummary(),
                'visits'             => $this->emptyVisitsSummary(),
                'medical_records'    => [
                    'pending_verification' => 0,
                    'uploaded_on_date'     => 0,
                ],
            ]);
        }

        $shiftCounts = ClinicShift::query()
            ->whereIn('medical_center_id', $targetCenterIds)
            ->whereDate('shift_date', $date)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $visitCounts = Visit::query()
            ->whereIn('medical_center_id', $targetCenterIds)
            ->whereDate('visit_date', $date)
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $pendingRecordsQuery = MedicalRecord::query()
            ->where('verification_status', VerificationStatus::PENDING->value);

        if ($selectedCenterId !== null) {
            $pendingRecordsQuery->where('medical_center_id', $selectedCenterId);
        } else {
            ClinicCenterScope::applyCenterFilter($pendingRecordsQuery, $user, 'medical_center_id', true);
        }

        $pendingVerificationCount = $pendingRecordsQuery->count();

        $uploadedRecordsQuery = MedicalRecord::query()
            ->whereDate('record_date', $date);

        if ($selectedCenterId !== null) {
            $uploadedRecordsQuery->where('medical_center_id', $selectedCenterId);
        } else {
            ClinicCenterScope::applyCenterFilter($uploadedRecordsQuery, $user, 'medical_center_id', true);
        }

        $uploadedOnDateCount = $uploadedRecordsQuery->count();

        $shiftsSummary = [
            'scheduled' => (int) ($shiftCounts[ShiftStatus::SCHEDULED->value] ?? 0),
            'active'    => (int) ($shiftCounts[ShiftStatus::ACTIVE->value] ?? 0),
            'paused'    => (int) ($shiftCounts[ShiftStatus::PAUSED->value] ?? 0),
            'closed'    => (int) ($shiftCounts[ShiftStatus::CLOSED->value] ?? 0),
        ];
        $shiftsSummary['total'] = array_sum($shiftsSummary);

        $visitsSummary = [
            'booked'           => (int) ($visitCounts[VisitStatus::BOOKED->value] ?? 0),
            'confirmed'        => (int) ($visitCounts[VisitStatus::CONFIRMED->value] ?? 0),
            'waiting'          => (int) ($visitCounts[VisitStatus::WAITING->value] ?? 0),
            'in_consultation'  => (int) ($visitCounts[VisitStatus::IN_CONSULTATION->value] ?? 0),
            'pending_lab'      => (int) ($visitCounts[VisitStatus::PENDING_LAB->value] ?? 0),
            'ready_for_review' => (int) ($visitCounts[VisitStatus::READY_FOR_REVIEW->value] ?? 0),
            'skipped_late'     => (int) ($visitCounts[VisitStatus::SKIPPED_LATE->value] ?? 0),
            'completed'        => (int) ($visitCounts[VisitStatus::COMPLETED->value] ?? 0),
            'cancelled'        => (int) ($visitCounts[VisitStatus::CANCELLED->value] ?? 0),
            'no_show'          => (int) ($visitCounts[VisitStatus::NO_SHOW->value] ?? 0),
        ];
        $visitsSummary['total'] = array_sum($visitsSummary);

        return response()->json([
            'date'               => $date,
            'medical_center_id'  => $selectedCenterId,
            'accessible_centers' => $accessibleCenters->map(fn (MedicalCenter $center): array => [
                'id'   => $center->id,
                'code' => $center->code,
                'name' => $center->name,
            ])->values(),
            'shifts'             => $shiftsSummary,
            'visits'             => $visitsSummary,
            'medical_records'    => [
                'pending_verification' => $pendingVerificationCount,
                'uploaded_on_date'     => $uploadedOnDateCount,
            ],
        ]);
    }

    protected function emptyShiftsSummary(): array
    {
        return [
            'total'     => 0,
            'scheduled' => 0,
            'active'    => 0,
            'paused'    => 0,
            'closed'    => 0,
        ];
    }

    protected function emptyVisitsSummary(): array
    {
        return [
            'total'            => 0,
            'booked'           => 0,
            'confirmed'        => 0,
            'waiting'          => 0,
            'in_consultation'  => 0,
            'pending_lab'      => 0,
            'ready_for_review' => 0,
            'skipped_late'     => 0,
            'completed'        => 0,
            'cancelled'        => 0,
            'no_show'          => 0,
        ];
    }
}