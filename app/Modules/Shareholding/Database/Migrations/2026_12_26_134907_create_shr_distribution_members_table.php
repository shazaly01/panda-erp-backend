<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_distribution_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('distribution_id')->constrained('shr_distributions')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('shr_members')->restrictOnDelete();
            $table->unsignedInteger('shares_at_end')->comment('أسهم العضو في نهاية السنة');
            $table->unsignedBigInteger('share_months')->comment('مجموع أسهم العضو في كل شهر من السنة');
            $table->decimal('amount', 18, 2);
            $table->timestamps();
            $table->unique(['distribution_id', 'member_id'], 'shr_distribution_member_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_distribution_members');
    }
};
