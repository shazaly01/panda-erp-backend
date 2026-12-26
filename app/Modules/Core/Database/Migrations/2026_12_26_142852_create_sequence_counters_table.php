<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * عدّاد مستقل لكل سنة أو شهر.
 * جدول sequences يحمل عدّاد الفترة الجارية وحدها، فكان الرجوع إلى تاريخ أقدم يبدأ العدّ من 1 ويكرر رقماً موجوداً.
 */
return new class extends Migration
{
    /** أين حُفظت أرقام كل تسلسل يُصفَّر سنوياً أو شهرياً */
    private const DOCUMENTS = [
        'acc_journal_entry'      => [['journal_entries', 'entry_number']],
        'acc_receipt'            => [['vouchers', 'number'], ['sales_invoice_payments', 'payment_number']],
        'acc_payment'            => [['vouchers', 'number'], ['sales_return_payments', 'payment_number']],
        'sales_invoice'          => [['sales_invoices', 'invoice_number']],
        'sales_return'           => [['sales_returns', 'return_number']],
        'pos_shift'              => [['pos_shifts', 'shift_number']],
        'hr_custody'             => [['hr_custodies', 'code']],
        'hr_payroll_batch'       => [['payroll_batches', 'number']],
        'hr_disciplinary_action' => [['hr_employee_disciplinary_actions', 'number']],
        'clinic_visit_code'      => [['clinic_visits', 'visit_code']],
    ];

    public function up(): void
    {
        Schema::create('sequence_counters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sequence_id')->constrained('sequences')->cascadeOnDelete();
            $table->string('period', 7)->comment('سنة مثل 2026، أو شهر مثل 2026-12');
            $table->unsignedBigInteger('next_value');
            $table->timestamps();

            $table->unique(['sequence_id', 'period'], 'seq_counter_period_unique');
        });

        $this->fillFromDocuments();
    }

    public function down(): void
    {
        Schema::dropIfExists('sequence_counters');
    }

    /**
     * استنتاج عدّاد كل فترة سابقة من أعلى رقم مسجل فيها. يقرأ المستندات ولا يغيّرها.
     * الفترة الجارية يبقى عدّادها كما هو، ولا يتقدم إلا إن كانت أرقام أعلى منه مستخدمة بالفعل.
     */
    public function fillFromDocuments(): void
    {
        $sequences = DB::table('sequences')
            ->whereIn('model', array_keys(self::DOCUMENTS))
            ->whereIn('reset_frequency', ['yearly', 'monthly'])
            ->get();

        foreach ($sequences as $sequence) {
            $livePeriod = $this->livePeriod($sequence);

            foreach ($this->highestNumbers($sequence) as $period => $highest) {
                $period = (string) $period;

                if ($period === $livePeriod) {
                    DB::table('sequences')
                        ->where('id', $sequence->id)
                        ->where('next_value', '<=', $highest)
                        ->update(['next_value' => $highest + 1, 'updated_at' => now()]);

                    continue;
                }

                DB::table('sequence_counters')->insert([
                    'sequence_id' => $sequence->id,
                    'period'      => $period,
                    'next_value'  => $highest + 1,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            }
        }
    }

    /** @return array<int|string, int> الفترة => أعلى رقم مسجل فيها */
    private function highestNumbers(object $sequence): array
    {
        $highest = [];
        [$pattern, $tokens] = $this->numberPattern($sequence->format);

        foreach (self::DOCUMENTS[$sequence->model] as [$table, $column]) {
            if (! Schema::hasColumn($table, $column)) {
                continue;
            }

            $documents = DB::table($table)->select(['id', $column])->whereNotNull($column)->lazyById(2000);

            foreach ($documents as $document) {
                if (! preg_match($pattern, (string) $document->{$column}, $matches)) {
                    continue;
                }

                $parts = array_combine($tokens, array_slice($matches, 1));
                $period = $this->periodOf($parts, $sequence->reset_frequency);

                if ($period !== null) {
                    $highest[$period] = max($highest[$period] ?? 0, (int) $parts['number']);
                }
            }
        }

        return $highest;
    }

    /**
     * تحويل صيغة الترقيم إلى نمط يقرأ السنة والشهر والعدّاد من الرقم، مع بادئة فرع اختيارية
     *
     * @return array{0: string, 1: array<int, string>}
     */
    private function numberPattern(string $format): array
    {
        $pattern = '';
        $tokens = [];
        $pieces = preg_split('/(\{(?:YM|Y|y|m|0+)\})/', str_replace(['{PREFIX}-', '{PREFIX}'], '', $format), -1, PREG_SPLIT_DELIM_CAPTURE);

        foreach ($pieces as $piece) {
            [$token, $expression] = match (true) {
                $piece === '{YM}'                       => ['YM', '(\d{4})'],
                $piece === '{Y}'                        => ['Y', '(\d{4})'],
                $piece === '{y}'                        => ['y', '(\d{2})'],
                $piece === '{m}'                        => ['m', '(\d{2})'],
                (bool) preg_match('/^\{0+\}$/', $piece) => ['number', '(\d+)'],
                default                                 => [null, preg_quote($piece, '/')],
            };

            $pattern .= $expression;

            if ($token !== null) {
                $tokens[] = $token;
            }
        }

        return ['/^(?:.+-)?' . $pattern . '$/u', $tokens];
    }

    /** @param array<string, string> $parts */
    private function periodOf(array $parts, string $frequency): ?string
    {
        $year = $parts['Y'] ?? (isset($parts['y']) ? '20' . $parts['y'] : null);
        $month = $parts['m'] ?? null;

        if (isset($parts['YM'])) {
            $year ??= '20' . substr($parts['YM'], 0, 2);
            $month ??= substr($parts['YM'], 2, 2);
        }

        if ($frequency === 'yearly') {
            return $year;
        }

        return $year !== null && $month !== null ? "{$year}-{$month}" : null;
    }

    private function livePeriod(object $sequence): ?string
    {
        if (empty($sequence->current_year)) {
            return null;
        }

        if ($sequence->reset_frequency === 'yearly') {
            return (string) $sequence->current_year;
        }

        return empty($sequence->current_month)
            ? null
            : sprintf('%04d-%02d', $sequence->current_year, $sequence->current_month);
    }
};
