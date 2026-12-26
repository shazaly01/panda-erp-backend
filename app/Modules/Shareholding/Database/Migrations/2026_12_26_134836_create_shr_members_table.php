<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shr_members', function (Blueprint $table): void {
            $table->id();
            $table->string('member_number', 30)->unique();
            $table->string('type', 15)->default('person')->comment('person | institution');
            $table->string('name');
            $table->string('national_id', 50)->nullable()->index()->comment('الرقم الوطني أو رقم سجل المؤسسة');
            $table->string('phone', 30)->nullable()->index();
            $table->string('email')->nullable();
            $table->string('address')->nullable();

            // المؤسسون مستثنون من الحد الأعلى للملكية
            $table->boolean('is_founder')->default(false);

            // pending: لم يكمل سداد أول سهم | active | suspended: مفصول بانتظار تسوية أسهمه | left
            $table->string('status', 15)->default('pending')->index();
            $table->date('joined_at')->nullable()->comment('تاريخ اكتمال سداد أول سهم');
            $table->date('left_at')->nullable();

            // قرار مجلس الإدارة بقبول العضوية
            $table->string('acceptance_ref', 100)->nullable();
            $table->date('acceptance_date')->nullable();

            // ربط اختياري بسجل قائم في النظام (لمعرفة ديون العضو قبل التنازل)
            $table->foreignId('employee_id')->nullable()->unique()->constrained('employees')->nullOnDelete();
            $table->foreignId('partner_id')->nullable()->unique()->constrained('partners')->nullOnDelete();

            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shr_members');
    }
};
