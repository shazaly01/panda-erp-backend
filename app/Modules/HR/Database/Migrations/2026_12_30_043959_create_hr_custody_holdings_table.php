<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * توزيع كمية العهدة: كل سطر يقول كم قطعة، وأين هي، وعند من.
 * السطر يُحذف عندما تنتهي كميته، والتاريخ الكامل محفوظ في hr_custody_logs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_custody_holdings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('custody_id')->constrained('hr_custodies')->cascadeOnDelete();
            $table->string('status', 40);
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('inventory_warehouses')->nullOnDelete();
            $table->string('condition', 30)->default('good');
            $table->unsignedInteger('quantity');
            $table->date('received_date')->nullable();
            $table->date('return_date')->nullable();
            $table->timestamps();

            $table->index(['custody_id', 'status']);
            $table->index(['employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_custody_holdings');
    }
};
