<?php

declare(strict_types=1);

namespace App\Modules\Accounting\DTO;

/**
 * العقد الموحد لنتيجة البحث في الحسابات والأطراف المساعدة.
 * المفاتيح القديمة محفوظة كما هي للتوافق، والمفاتيح الجديدة إضافية.
 */
final class PartySearchResult
{
    public function __construct(
        public readonly string $key,
        public readonly string $code,
        public readonly string $name,
        public readonly string $typeKey,
        public readonly string $typeLabel,
        public readonly string $badgeColor,
        public readonly ?int $accountId,
        public readonly ?string $partyType,
        public readonly ?string $partyId,
        public readonly string $parentAccountName,
        public readonly bool $requiresCostCenter = false,
        public readonly ?string $statementType = null,   // نوع كشف الحساب المقابل: account / customer / supplier / employee
        public readonly ?int $statementId = null,
        public readonly ?float $balance = null,          // الرصيد الحالي بطبيعة الدور (موجب = مستحق للمنشأة للعميل والموظف، وعليها للمورد)
        public readonly ?string $balanceHint = null,     // وصف مختصر للرصيد: (عليه / له)
        public readonly ?string $statusLabel = null,     // حالة الطرف إن لم يكن نشطاً (موقوف / غير نشط ...)
        public readonly bool $disabled = false,
        public readonly ?string $disabledReason = null,
        public readonly ?string $phone = null,
        public readonly int $score = 0,
    ) {}

    public function toArray(): array
    {
        return [
            'key'                  => $this->key,
            'code'                 => $this->code,
            'name'                 => $this->name,
            'type_key'             => $this->typeKey,
            'type_label'           => $this->typeLabel,
            'badge_color'          => $this->badgeColor,
            'account_id'           => $this->accountId,
            'party_type'           => $this->partyType,
            'party_id'             => $this->partyId,
            'requires_cost_center' => $this->requiresCostCenter,
            'parent_account_name'  => $this->parentAccountName,
            'statement_type'       => $this->statementType,
            'statement_id'         => $this->statementId,
            'balance'              => $this->balance,
            'balance_hint'         => $this->balanceHint,
            'status_label'         => $this->statusLabel,
            'disabled'             => $this->disabled,
            'disabled_reason'      => $this->disabledReason,
            'phone'                => $this->phone,
        ];
    }

    /**
     * درجة التطابق النصي: كود أو هاتف مطابق تماماً، ثم ما يبدأ بالنص، ثم ما يحتويه
     */
    public static function matchScore(string $query, array $exactFields, array $textFields): int
    {
        $needle = mb_strtolower(trim($query));

        foreach ($exactFields as $value) {
            if ($value !== null && $value !== '' && mb_strtolower((string) $value) === $needle) {
                return 100;
            }
        }

        foreach (array_merge($exactFields, $textFields) as $value) {
            if ($value !== null && $value !== '' && str_starts_with(mb_strtolower((string) $value), $needle)) {
                return 70;
            }
        }

        return 40;
    }
}
