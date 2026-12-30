<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['sales_invoice_items', 'sales_return_items'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('kitchen_section_id')->nullable()
                    ->comment('القسم الذي حضّر الصنف: موادُه صُرفت مصروفاً فلا تكلفة ولا مخزون عند البيع')
                    ->constrained('kit_sections')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('kitchen_section_id');
            });
        }
    }
};
