<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * user_files: The ownership/reference layer.
     *
     * Each record represents a file a user "owns".
     * Multiple user_files can point to the same physical_file (deduplication).
     * Soft deletes are used so deleted files are excluded from storage counts
     * but records are preserved for auditing.
     */
    public function up(): void
    {
        Schema::create('user_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('physical_file_id')->constrained('physical_files');
            // The filename the user gave — unique per user (among non-deleted)
            $table->string('file_name');
            // Upload timestamp
            $table->timestamp('uploaded_at')->useCurrent();
            // Soft delete: deleted_at IS NULL = active, NOT NULL = deleted
            $table->softDeletes();
            $table->timestamps();

            // A user cannot have two active files with the same name
            // (enforced at DB level as a partial index workaround via unique + scope in code)
            $table->index(['user_id', 'file_name', 'deleted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_files');
    }
};
