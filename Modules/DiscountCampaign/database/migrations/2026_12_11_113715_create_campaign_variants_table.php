<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('campaign_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('discount_campaigns')->cascadeOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();

            $table->enum('discount_type', ['percent', 'fixed']);
            $table->unsignedBigInteger('discount_value');

            $table->unsignedBigInteger('previous_discount_value')->nullable();
            $table->string('previous_discount_type')->nullable();
            $table->timestamp('previous_discount_start_at')->nullable();
            $table->timestamp('previous_discount_end_at')->nullable();

            $table->timestamp('applied_at')->nullable();

            $table->timestamps();

            $table->unique(['campaign_id', 'variant_id']);
            $table->index('product_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_variants');
    }
};