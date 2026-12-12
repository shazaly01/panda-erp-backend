<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * إضافة مؤشر المفاتيح النظامية (is_system) والحذف الناعم (SoftDeletes) لجدول الربط المحاسبي
     * لحماية مفاتيح النظام وتمكين الشركات من إنشاء وحذف مفاتيح مخصصة بمرونة
     */
    public function up(): void
    {
        Schema::table('account_mappings', function (Blueprint $table): void {
            if (!Schema::hasColumn('account_mappings', 'is_system')) {
                $table->boolean('is_system')
                    ->default(true)
                    ->after('name')
                    ->comment('true = مفتاح نظامي محمي، false = مفتاح مخصص أضافته الشركة');
            }

            if (!Schema::hasColumn('account_mappings', 'deleted_at')) {
                $table->softDeletes();
            }
        });
    }

    /**
     * التراجع عن الإضافات
     */
    public function down(): void
    {
        Schema::table('account_mappings', function (Blueprint $table): void {
            if (Schema::hasColumn('account_mappings', 'deleted_at')) {
                $table->dropSoftDeletes();
            }

            if (Schema::hasColumn('account_mappings', 'is_system')) {
                $table->dropColumn('is_system');
            }
        });
    }
};
