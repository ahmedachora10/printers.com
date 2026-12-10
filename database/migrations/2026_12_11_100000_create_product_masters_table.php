<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * البطاقة الرئيسية للمنتج (أجوبة العميل 10 ديسمبر): ما يشترك فيه المنتج بين
 * الفروع — الاسم والرمز والفئة والوحدة والصور والوصف والمتغيّرات — يعدّله مدير
 * النظام. وصفُّ `products` يبقى نسخةَ الفرع بمفاتيحها الأجنبية كلها، يملك الفرعُ
 * فيه سعره وحدّه الأدنى وتفعيله ورصيده، وتُكتب عليه الحقول المشتركة من البطاقة.
 *
 * `product_master_id` يبقى nullable: الصفوف القائمة تُجمع في بطاقات بأمر
 * `inventory:build-masters` بعد مراجعة تقريره، وكل صفٍّ جديد يأخذ بطاقته عند إنشائه.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_masters', function (Blueprint $table) {
            $table->id();
            // المتغيّر (لون/مقاس) بطاقةٌ برمزها ورصيدها، أبوها يجمعها.
            $table->foreignId('variant_of_id')->nullable()->constrained('product_masters')->nullOnDelete();
            $table->string('name');
            // الاسم مطبَّعاً (App\Support\ArabicName) — مفتاح منع التكرار.
            $table->string('name_key')->index();
            $table->string('sku', 100)->nullable()->unique();
            $table->string('barcode', 100)->nullable()->index();
            $table->foreignId('category_id')->constrained('product_categories');
            $table->foreignId('unit_id')->constrained('product_units');
            $table->string('pricing_type', 10)->default('unit');
            $table->foreignId('purchase_unit_id')->nullable()->constrained('product_units')->nullOnDelete();
            $table->decimal('purchase_unit_factor', 12, 4)->nullable();
            $table->text('description')->nullable();
            $table->string('color', 50)->nullable();
            $table->string('size', 50)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('product_master_id')->nullable()->after('id')->constrained('product_masters');
            $table->unique(['product_master_id', 'branch_id']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropForeign(['product_master_id']);
            $table->dropUnique(['product_master_id', 'branch_id']);
            $table->dropColumn('product_master_id');
        });

        Schema::dropIfExists('product_masters');
    }
};
