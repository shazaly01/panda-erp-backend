<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_custody_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('custody_id')->constrained('hr_custodies')->cascadeOnDelete();
            $table->string('action', 40);
            $table->foreignId('from_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('to_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('inventory_warehouses')->nullOnDelete();
            $table->date('action_date');
            $table->string('condition', 30)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('performed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['custody_id', 'action_date']);
            $table->index('action');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_custody_logs');
    }
};
