<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_surplus_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->date('effective_from')->index()->comment('تُطبق على السنوات المالية التي تنتهي في هذا التاريخ أو بعده');
            $table->string('decision_ref', 100);
            $table->date('decision_date')->nullable();
            $table->decimal('members_percent', 5, 2)->default(100)->comment('نصيب الأعضاء من الباقي بعد البنود، وما زاد للاحتياطي العام');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_surplus_policies');
    }
};
