<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * الإجراءات الوظيفية: كل نقل أو ترقية أو إنهاء خدمة أو إعادة للخدمة قرار مستقل يحفظ الوضع قبله وبعده
     */
    public function up(): void
    {
        Schema::create('hr_employee_actions', function (Blueprint $table): void {
            $table->id();
            $table->string('number', 30)->unique();
            $table->string('type', 20)->comment('transfer | promotion | termination | reinstatement');
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->string('status', 15)->default('pending')->comment('pending | approved | executed | rejected | cancelled');

            $table->date('effective_date')->comment('أول يوم في الوضع الجديد، وفي إنهاء الخدمة آخر يوم عمل');
            $table->date('execute_on')->comment('يوم تغيير ملف الموظف: تاريخ السريان، أو اليوم التالي لآخر يوم عمل');
            $table->string('exit_reason', 20)->nullable()->comment('سبب إنهاء الخدمة');
            $table->string('reason', 500)->nullable();

            // الوضع قبل القرار وبعده
            $table->foreignId('from_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('to_department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->foreignId('from_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('to_position_id')->nullable()->constrained('positions')->nullOnDelete();
            $table->foreignId('from_manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('to_manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->string('from_status', 50)->nullable();
            $table->string('to_status', 50)->nullable();
            $table->decimal('from_salary', 12, 2)->nullable();
            $table->decimal('to_salary', 12, 2)->nullable()->comment('فارغ: الراتب لا يتغير');
            $table->foreignId('from_contract_id')->nullable()->constrained('contracts')->nullOnDelete();
            $table->foreignId('to_contract_id')->nullable()->constrained('contracts')->nullOnDelete();

            // خيارات القرار
            $table->boolean('ends_supervision')->default(false)->comment('يترك الإشراف على أقسامه');
            $table->foreignId('team_manager_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->boolean('switches_account')->default(false)->comment('إيقاف حساب الدخول عند الخروج، وتفعيله عند العودة');
            $table->boolean('deducts_loans')->default(false)->comment('خصم باقي السلف من آخر راتب');
            $table->decimal('gratuity_amount', 12, 2)->nullable()->comment('مكافأة نهاية الخدمة');
            $table->foreignId('payroll_input_id')->nullable()->constrained('hr_payroll_inputs')->nullOnDelete();
            $table->foreignId('disciplinary_action_id')->nullable()->constrained('hr_employee_disciplinary_actions')->nullOnDelete();

            $table->json('undo')->nullable()->comment('ما غيّره القرار خارج ملف الموظف، لإرجاعه عند الإلغاء');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->string('execution_error', 500)->nullable()->comment('سبب تعذر التنفيذ في موعده');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 255)->nullable()->comment('سبب الرفض أو الإلغاء');

            $table->timestamps();
            $table->softDeletes();

            $table->index(['employee_id', 'status']);
            $table->index(['status', 'execute_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hr_employee_actions');
    }
};
