<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_planning_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trip_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unique(['trip_id', 'user_id']);
            $table->char('fingerprint', 64);
            $table->json('content');
            $table->timestamps();
        });
        Schema::table('itinerary_stops', function (Blueprint $table) {
            $table->string('planning_category', 16)->nullable();
            $table->json('planning_sources')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('itinerary_stops', fn (Blueprint $table) => $table->dropColumn(['planning_category', 'planning_sources']));
        Schema::dropIfExists('trip_planning_drafts');
    }
};
