<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loy_segment_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('loy_members')->restrictOnDelete();
            $table->foreignId('from_segment_id')->constrained('loy_segments')->restrictOnDelete();
            $table->foreignId('to_segment_id')->constrained('loy_segments')->restrictOnDelete();
            $table->string('reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loy_segment_transfers');
    }
};
