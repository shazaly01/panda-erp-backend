<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * مفاتيح التوجيه التي تشير إلى مجلّد الخزائن ومجلّد البنوك (ثابتة هنا عمداً ليبقى أثر الهجرة ثابتاً)
     */
    private const GROUP_ACCOUNT_KEYS = ['treasury_box_parent', 'treasury_bank_parent'];

    /**
     * حسابا "النقدية بالصناديق" و"النقدية بالبنوك" مجلّدان تُولَّد داخلهما حسابات الخزائن والبنوك آلياً،
     * لكنهما كانا مُعلَّمين كحسابين حركيين (ليقبلهما التوجيه المحاسبي)، فظهرا في القيود والسندات
     * وسُجّلت عليهما مبالغ لا تظهر في رصيد أي خزينة أو بنك.
     *
     * يُحوَّل الحساب المربوط بمفتاحي الأب (حسب التوجيه الفعلي للعميل لا حسب الكود) إلى حساب رئيسي.
     * القيود المسجلة سابقاً عليهما تبقى كما هي (التقارير تجمعها مع الأبناء)، ولا يُمس أي مبلغ.
     */
    public function up(): void
    {
        $accountIds = $this->parentAccountIds();
        if ($accountIds === []) {
            return;
        }

        DB::table('accounts')
            ->whereIn('id', $accountIds)
            ->where('is_transactional', true)
            ->update(['is_transactional' => false, 'updated_at' => now()]);

        $this->forgetMappingCache();
    }

    public function down(): void
    {
        $accountIds = $this->parentAccountIds();
        if ($accountIds === []) {
            return;
        }

        DB::table('accounts')
            ->whereIn('id', $accountIds)
            ->update(['is_transactional' => true, 'updated_at' => now()]);

        $this->forgetMappingCache();
    }

    /**
     * الحسابات المربوطة بمفاتيح الأب في كل الفروع
     *
     * @return array<int, int>
     */
    protected function parentAccountIds(): array
    {
        return DB::table('account_mappings')
            ->whereIn('key', self::GROUP_ACCOUNT_KEYS)
            ->whereNull('deleted_at')
            ->whereNotNull('account_id')
            ->pluck('account_id')
            ->unique()
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    protected function forgetMappingCache(): void
    {
        DB::table('account_mappings')
            ->whereIn('key', self::GROUP_ACCOUNT_KEYS)
            ->get(['key', 'branch_id'])
            ->each(fn ($mapping) => Cache::forget("account_mapping_{$mapping->key}_{$mapping->branch_id}"));
    }
};
