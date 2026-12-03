<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trip_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('imported_mail_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('source', 12);
            $table->string('status', 16);
            $table->string('title');
            $table->text('source_text')->nullable();
            $table->json('extracted')->nullable();
            $table->string('upload_key', 64)->nullable()->unique();
            $table->timestamps();
            $table->index(['user_id', 'status']);
        });
        Schema::create('booking_import_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('booking_import_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('file_path')->nullable()->index();
            $table->string('mime_type', 32);
            $table->char('content_hash', 64)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_import_files');
        Schema::dropIfExists('booking_imports');
    }
};
