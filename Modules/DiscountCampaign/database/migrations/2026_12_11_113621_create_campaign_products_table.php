<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('discount_campaigns')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();

            // منبع انتخاب
            $table->enum('source', ['manual', 'by_category', 'by_product'])->default('manual');
            $table->unsignedBigInteger('source_category_id')->nullable();

            // تخفیف اختصاصی همین محصول در کمپین
            $table->enum('discount_type', ['percent', 'fixed']);
            $table->unsignedBigInteger('discount_value');

            // مقادیر قبلی برای بازگردانی
            $table->unsignedBigInteger('previous_discount_value')->nullable();
            $table->string('previous_discount_type')->nullable();
            $table->timestamp('previous_discount_start_at')->nullable();
            $table->timestamp('previous_discount_end_at')->nullable();

            $table->timestamp('applied_at')->nullable();

            $table->timestamps();

            $table->unique(['campaign_id', 'product_id']);
            $table->index('source_category_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_products');
    }
};