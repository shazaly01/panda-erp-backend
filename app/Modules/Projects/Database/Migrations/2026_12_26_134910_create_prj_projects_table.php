<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prj_projects', function (Blueprint $table): void {
            $table->id();

            // الاسم والكود والأرقام كلها في مركز التكلفة، وهذه بطاقة المشروع فقط
            $table->foreignId('cost_center_id')->constrained('cost_centers')->restrictOnDelete();
            $table->string('status', 15)->default('active')->index()->comment('planned | active | closed');
            $table->string('funding_type', 15)->comment('internal: تمويل من المنشأة | external: تمويل خارجي');
            $table->decimal('supervisors_percent', 5, 2)->default(0)->comment('نصيب المشرفين من ربح المشروع');
            $table->decimal('opening_loss', 18, 2)->default(0)->comment('خسارة سابقة لاستخدام النظام تُغطى قبل نصيب المشرفين');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('prj_projects');
    }
};
