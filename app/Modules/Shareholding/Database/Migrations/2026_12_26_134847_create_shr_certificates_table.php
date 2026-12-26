<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_certificates', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 30)->unique();
            $table->foreignId('member_id')->constrained('shr_members')->restrictOnDelete();

            // نطاق أرقام الأسهم: الرقم يلازم السهم مدى الحياة وينتقل معه عند التنازل
            $table->unsignedBigInteger('serial_from');
            $table->unsignedBigInteger('serial_to');
            $table->unsignedInteger('shares_count');
            $table->decimal('unit_value', 18, 2);

            $table->date('issued_at');
            $table->string('status', 15)->default('active')->index()->comment('active | cancelled');
            $table->date('cancelled_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->foreignId('movement_id')->nullable()->constrained('shr_movements')->nullOnDelete();
            $table->timestamps();
            $table->index(['member_id', 'status']);
            $table->index('serial_to');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_certificates');
    }
};
