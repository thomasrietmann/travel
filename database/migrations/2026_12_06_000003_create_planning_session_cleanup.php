<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planning_session_cleanup', function (Blueprint $table) {
            $table->string('session_id', 200)->primary();
            $table->timestamp('retry_after')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planning_session_cleanup');
    }
};
