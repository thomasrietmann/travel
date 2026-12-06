<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('itinerary_stops', function (Blueprint $table) {
            $table->string('kind', 16)->default('stop');
            $table->decimal('distance_km', 8, 2)->nullable();
            $table->unsignedInteger('duration_minutes')->nullable();
            $table->text('notes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('itinerary_stops', fn (Blueprint $table) => $table->dropColumn(['kind', 'distance_km', 'duration_minutes', 'notes']));
    }
};
