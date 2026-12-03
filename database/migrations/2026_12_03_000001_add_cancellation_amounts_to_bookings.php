<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->decimal('cancellation_fee', 10, 2)->nullable();
            $table->boolean('fee_settled')->default(false);
            $table->decimal('refund_amount', 10, 2)->nullable();
            $table->boolean('refund_received')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn(['cancellation_fee', 'fee_settled', 'refund_amount', 'refund_received']));
    }
};
