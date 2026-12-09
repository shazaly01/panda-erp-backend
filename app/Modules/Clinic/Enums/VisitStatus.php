<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Enums;

enum VisitStatus: string
{
    case BOOKED = 'booked';
    case CONFIRMED = 'confirmed';
    case WAITING = 'waiting';
    case IN_CONSULTATION = 'in_consultation';
    case PENDING_LAB = 'pending_lab';
    case READY_FOR_REVIEW = 'ready_for_review';
    case SKIPPED_LATE = 'skipped_late';
    case COMPLETED = 'completed';
    case CANCELLED = 'cancelled';
    case NO_SHOW = 'no_show';

    public function label(): string
    {
        return match ($this) {
            self::BOOKED => 'محجوز',
            self::CONFIRMED => 'مؤكد الحضور',
            self::WAITING => 'في الانتظار',
            self::IN_CONSULTATION => 'داخل غرفة الطبيب',
            self::PENDING_LAB => 'في المعمل / الأشعة',
            self::READY_FOR_REVIEW => 'جاهز لمراجعة النتيجة',
            self::SKIPPED_LATE => 'متأخر',
            self::COMPLETED => 'مكتمل',
            self::CANCELLED => 'ملغي',
            self::NO_SHOW => 'لم يحضر',
        };
    }

    public function isInActiveQueue(): bool
    {
        return in_array($this, [
            self::WAITING,
            self::IN_CONSULTATION,
            self::PENDING_LAB,
            self::READY_FOR_REVIEW,
        ], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::COMPLETED,
            self::CANCELLED,
            self::NO_SHOW,
        ], true);
    }
}