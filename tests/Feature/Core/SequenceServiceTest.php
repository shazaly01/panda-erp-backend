<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Modules\Accounting\Models\Currency;
use App\Modules\Core\Services\SequenceService;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * الترقيم لا يكرر رقماً مهما تنقلت تواريخ المستندات بين السنوات والأشهر
 */
class SequenceServiceTest extends ApiTestCase
{
    protected SequenceService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(SequenceService::class);
    }

    public function test_going_back_to_an_earlier_year_continues_its_numbers_and_returning_does_too(): void
    {
        $this->sequence('test_yearly', 'T-{Y}-{0000}', 'yearly', 2025, 12);

        $this->assertSame('T-2025-0001', $this->number('test_yearly', '2025-06-01'));
        $this->assertSame('T-2025-0002', $this->number('test_yearly', '2025-12-31'));
        $this->assertSame('T-2026-0001', $this->number('test_yearly', '2026-01-01'));
        $this->assertSame('T-2025-0003', $this->number('test_yearly', '2025-12-31'));
        $this->assertSame('T-2026-0002', $this->number('test_yearly', '2026-01-02'));
        $this->assertSame('T-2025-0004', $this->number('test_yearly', '2025-12-31'));
    }

    public function test_months_are_counted_separately(): void
    {
        $this->sequence('test_monthly', 'M-{YM}-{0000}', 'monthly', 2025, 12);

        $this->assertSame('M-2512-0001', $this->number('test_monthly', '2025-12-30'));
        $this->assertSame('M-2601-0001', $this->number('test_monthly', '2026-01-01'));
        $this->assertSame('M-2512-0002', $this->number('test_monthly', '2025-12-31'));
        $this->assertSame('M-2601-0002', $this->number('test_monthly', '2026-01-02'));
    }

    public function test_a_never_reset_sequence_ignores_dates(): void
    {
        $this->sequence('test_never', 'N-{0000}', 'never', null, null, 7);

        $this->assertSame('N-0007', $this->number('test_never', '2026-01-01'));
        $this->assertSame('N-0008', $this->number('test_never', '2024-01-01'));
        $this->assertSame('N-0009', $this->number('test_never', '2026-01-01'));
        $this->assertSame(0, DB::table('sequence_counters')->count());
    }

    public function test_next_number_set_from_the_settings_screen_survives_a_visit_to_another_year(): void
    {
        $id = $this->sequence('test_yearly', 'T-{Y}-{0000}', 'yearly', 2026, 1);
        DB::table('sequences')->where('id', $id)->update(['next_value' => 1000]);

        $this->assertSame('T-2026-1000', $this->number('test_yearly', '2026-02-01'));
        $this->assertSame('T-2025-0001', $this->number('test_yearly', '2025-02-01'));
        $this->assertSame('T-2026-1001', $this->number('test_yearly', '2026-02-01'));
    }

    public function test_installing_on_a_running_system_reads_past_years_and_keeps_the_current_number(): void
    {
        $id = $this->sequence('acc_journal_entry', 'JE-{Y}-{00000}', 'yearly', 2026, 12, 90);
        $this->entries(['JE-2024-00007', 'JE-2025-00012', 'JE-2025-00340', 'JE-2026-00089', 'يدوي-5', null]);

        $this->installCounters();

        $this->assertEquals(['2024' => 8, '2025' => 341], DB::table('sequence_counters')->where('sequence_id', $id)->pluck('next_value', 'period')->all());
        $this->assertSame('JE-2026-00090', $this->number('acc_journal_entry', '2026-12-26'));
        $this->assertSame('JE-2025-00341', $this->number('acc_journal_entry', '2025-12-31'));
        $this->assertSame('JE-2026-00091', $this->number('acc_journal_entry', '2026-12-26'));
    }

    public function test_installing_repairs_a_counter_that_already_restarted(): void
    {
        $this->sequence('acc_journal_entry', 'JE-{Y}-{00000}', 'yearly', 2025, 12, 1);
        $this->entries(['JE-2025-00340', 'JE-2026-00004']);

        $this->installCounters();

        $this->assertSame('JE-2025-00341', $this->number('acc_journal_entry', '2025-12-31'));
        $this->assertSame('JE-2026-00005', $this->number('acc_journal_entry', '2026-01-05'));
    }

    public function test_installing_reads_branch_prefixes_and_every_table_sharing_the_sequence(): void
    {
        $user = $this->actingAsAdmin();
        $currency = $this->currency();
        $id = $this->sequence('acc_receipt', 'REC-{Y}-{00000}', 'yearly', 2026, 12, 5);

        foreach (['REC-2025-00003', 'KH-REC-2025-00021', 'PAY-2025-00099'] as $number) {
            DB::table('vouchers')->insert([
                'number' => $number, 'type' => 'receipt', 'date' => '2025-05-01', 'currency_id' => $currency, 'amount' => 1, 'created_by' => $user->id ?? auth()->id(),
            ]);
        }

        $this->installCounters();

        $this->assertEquals(['2025' => 22], DB::table('sequence_counters')->where('sequence_id', $id)->pluck('next_value', 'period')->all());
    }

    private function number(string $code, string $date): string
    {
        return $this->service->generateNumber($code, null, null, $date);
    }

    private function sequence(string $code, string $format, string $frequency, ?int $year, ?int $month, int $next = 1): int
    {
        DB::table('sequences')->where('model', $code)->delete();

        return DB::table('sequences')->insertGetId([
            'model' => $code, 'branch_id' => null, 'format' => $format, 'reset_frequency' => $frequency,
            'next_value' => $next, 'current_year' => $year, 'current_month' => $month,
        ]);
    }

    /** @param array<int, string|null> $numbers */
    private function entries(array $numbers): void
    {
        $currency = $this->currency();

        foreach ($numbers as $number) {
            DB::table('journal_entries')->insert([
                'entry_number' => $number, 'date' => '2025-05-01', 'currency_id' => $currency, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function currency(): int
    {
        return Currency::firstOrCreate(['code' => 'SDG'], ['name' => 'جنيه سوداني', 'symbol' => 'SDG', 'exchange_rate' => 1.0, 'is_base' => true])->id;
    }

    /** تشغيل ملء العدّادات كما يحدث عند التحديث في نظام يعمل */
    private function installCounters(): void
    {
        (require base_path('app/Modules/Core/Database/Migrations/2026_12_26_142852_create_sequence_counters_table.php'))->fillFromDocuments();
    }
}
