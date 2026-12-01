<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('gateway_channel_id')
                ->nullable()
                ->after('coupon_id')
                ->constrained('channels')
                ->nullOnDelete();

            $table->bigInteger('gateway_commission_percent')
                ->default(0)
                ->after('gateway_channel_id');

            $table->bigInteger('gateway_commission_amount')
                ->default(0)
                ->after('gateway_commission_percent')
                ->comment('مبلغ کمیسیون به تومان');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('gateway_channel_id');
            $table->dropColumn('gateway_commission_percent');
            $table->dropColumn('gateway_commission_amount');
        });
    }
};
