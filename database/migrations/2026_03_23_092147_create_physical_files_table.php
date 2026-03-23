<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * physical_files: The deduplication layer.
     *
     * This table stores ONE record per unique file hash.
     * If two users upload the same file (same hash), only ONE physical_file
     * record exists. Both users get their own user_files record pointing here.
     */
    public function up(): void
    {
        Schema::create('physical_files', function (Blueprint $table) {
            $table->id();
            // SHA-256 hash of the file content — unique per distinct file
            $table->string('file_hash', 64)->unique();
            // The actual size of this physical file in bytes
            $table->unsignedBigInteger('file_size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('physical_files');
    }
};
