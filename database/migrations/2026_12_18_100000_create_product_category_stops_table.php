<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تاسك 262(ب) — «نشط / موقوف» لكل فرع (أجوبة العميل 17/12، الخيار ب): صفٌّ = الفئة موقوفة
 * في ذلك الفرع، فلا تُعرض عند إضافة منتج جديد فيه، والمنتجات القديمة تبقى عليها.
 * جدولٌ مستقل لا عمودٌ على branch_product_category: الفئة العامة لا صفوف لها هناك.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_category_stops', function (Blueprint $table) {
            $table->foreignId('product_category_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->primary(['product_category_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_category_stops');
    }
};
