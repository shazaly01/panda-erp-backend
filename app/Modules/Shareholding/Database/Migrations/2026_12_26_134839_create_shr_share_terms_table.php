<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_share_terms', function (Blueprint $table): void {
            $table->id();
            $table->date('effective_from')->index();
            $table->decimal('share_value', 18, 2);
            $table->decimal('entry_fee', 18, 2)->default(0);
            $table->decimal('max_ownership_percent', 5, 2)->nullable()->comment('الحد الأعلى لملكية العضو من الأسهم، فارغ = بلا حد');
            $table->string('decision_ref', 100)->comment('رقم قرار الجمعية العمومية');
            $table->date('decision_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_share_terms');
    }
};
