<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_members', function (Blueprint $table): void {
            $table->id();
            $table->string('member_number', 50)->unique();
            $table->foreignId('partner_id')->unique()->constrained('partners')->restrictOnDelete();
            $table->string('phone', 20)->unique()->comment('هاتف العميل بالصيغة الدولية الموحدة، وهو هوية العضوية');
            $table->foreignId('segment_id')->constrained('loy_segments')->restrictOnDelete();
            $table->foreignId('level_id')->nullable()->constrained('loy_levels')->restrictOnDelete();
            $table->dateTime('joined_at');
            $table->dateTime('first_purchase_at')->nullable()->comment('فارغ: عميل محتمل');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_members');
    }
};
