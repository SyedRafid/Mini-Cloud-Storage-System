<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            // Storage limit in bytes (500 MB = 524,288,000 bytes)
            $table->unsignedBigInteger('storage_limit')->default(524288000);
            // Track used storage in bytes for fast lookups (important for performance)
            $table->unsignedBigInteger('storage_used')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
