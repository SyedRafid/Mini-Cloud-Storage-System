<?php

namespace App\Services;

use App\Models\PhysicalFile;
use App\Models\User;
use App\Models\UserFile;
use Illuminate\Support\Facades\DB;

class FileService
{
    /**
     * Upload a file for a user.
     *
     * Concurrency Strategy:
     * We use SELECT ... FOR UPDATE (pessimistic locking) on the user row.
     * This ensures that if two simultaneous requests come in for the same user,
     * only one can proceed at a time — the second waits for the first to commit,
     * then re-reads the updated storage_used value before deciding.
     *
     * Deduplication Strategy:
     * We check if a PhysicalFile with the same hash already exists.
     * If yes → reuse it (no new physical record, no extra storage counted).
     * If no  → create a new PhysicalFile record.
     * Either way, a new UserFile ownership record is created for this user.
     */
    public function upload(User $user, string $fileName, int $fileSize, string $fileHash): array
    {
        return DB::transaction(function () use ($user, $fileName, $fileSize, $fileHash) {

            // --- CONCURRENCY LOCK ---
            // Lock the user row for the duration of this transaction.
            // Other concurrent uploads for the same user will block here
            // until this transaction commits or rolls back.
            $user = User::lockForUpdate()->findOrFail($user->id);

            // --- DUPLICATE FILE NAME CHECK ---
            $exists = UserFile::where('user_id', $user->id)
                ->where('file_name', $fileName)
                ->whereNull('deleted_at')
                ->exists();

            if ($exists) {
                throw new \Exception("A file named '{$fileName}' already exists. Please delete it before re-uploading.", 409);
            }

            // --- DEDUPLICATION CHECK ---
            // Check if this exact file content already exists (by hash).
            $physicalFile = PhysicalFile::where('file_hash', $fileHash)->first();
            $isDuplicate = $physicalFile !== null;

            // Only charge storage if this is a NEW physical file.
            // If it's a duplicate, the file content is already "stored",
            // so the user pays 0 additional storage for it.
            $storageCharge = $isDuplicate ? 0 : $fileSize;

            // --- QUOTA CHECK ---
            if (!$user->canUpload($storageCharge)) {
                $remainingMB = round($user->remaining_storage / 1048576, 2);
                $fileSizeMB  = round($fileSize / 1048576, 2);
                throw new \Exception(
                    "Storage limit exceeded. File size: {$fileSizeMB} MB, Available: {$remainingMB} MB.",
                    422
                );
            }

            // --- PHYSICAL FILE (create only if new) ---
            if (!$isDuplicate) {
                $physicalFile = PhysicalFile::create([
                    'file_hash' => $fileHash,
                    'file_size' => $fileSize,
                ]);
            }

            // --- OWNERSHIP RECORD ---
            $userFile = UserFile::create([
                'user_id'          => $user->id,
                'physical_file_id' => $physicalFile->id,
                'file_name'        => $fileName,
                'uploaded_at'      => now(),
            ]);

            // --- UPDATE USER STORAGE ---
            // Increment storage_used atomically using DB increment
            // to avoid race conditions even outside the lock scope.
            $user->increment('storage_used', $storageCharge);

            return [
                'file'         => $this->formatFile($userFile, $physicalFile),
                'is_duplicate' => $isDuplicate,
                'storage_charged_bytes' => $storageCharge,
            ];
        });
    }

    /**
     * Delete a user's file (soft delete).
     * Frees up the storage from the user's quota.
     */
    public function delete(User $user, int $fileId): UserFile
    {
        return DB::transaction(function () use ($user, $fileId) {

            // Lock user row to safely update storage_used
            $user = User::lockForUpdate()->findOrFail($user->id);

            $userFile = UserFile::where('user_id', $user->id)
                ->where('id', $fileId)
                ->whereNull('deleted_at')
                ->with('physicalFile')
                ->first();

            if (!$userFile) {
                throw new \Exception("File not found or already deleted.", 404);
            }

            // Check if this physical file is shared with other users.
            // If yes, deleting this user's reference doesn't free physical storage,
            // but we still remove the storage charge from THIS user's quota
            // (since we charged them 0 for a duplicate, we deduct 0).
            $isShared = UserFile::where('physical_file_id', $userFile->physical_file_id)
                ->where('user_id', '!=', $user->id)
                ->whereNull('deleted_at')
                ->exists();

            // Determine how much storage to free for this user.
            // If the file was a duplicate (shared), they were charged 0 → free 0.
            // We determine this by checking if they are the "original" uploader
            // (i.e., the first user_files record for this physical_file).
            $originalUpload = UserFile::where('physical_file_id', $userFile->physical_file_id)
                ->orderBy('id')
                ->first();

            $wasOriginalUploader = $originalUpload && $originalUpload->id === $userFile->id;
            $storageToFree = ($wasOriginalUploader && !$isShared) || ($wasOriginalUploader)
                ? $userFile->physicalFile->file_size
                : 0;

            // Soft delete the ownership record
            $userFile->delete();

            // Free storage from user's quota
            if ($storageToFree > 0) {
                $user->decrement('storage_used', min($storageToFree, $user->storage_used));
            }

            return $userFile;
        });
    }

    /**
     * Get a user's storage summary.
     */
    public function storageSummary(User $user): array
    {
        $activeFilesCount = UserFile::where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->count();

        return [
            'storage_limit_bytes'     => $user->storage_limit,
            'storage_limit_mb'        => round($user->storage_limit / 1048576, 2),
            'storage_used_bytes'      => $user->storage_used,
            'storage_used_mb'         => round($user->storage_used / 1048576, 2),
            'storage_remaining_bytes' => $user->remaining_storage,
            'storage_remaining_mb'    => round($user->remaining_storage / 1048576, 2),
            'total_active_files'      => $activeFilesCount,
            'usage_percentage'        => $user->storage_limit > 0
                ? round(($user->storage_used / $user->storage_limit) * 100, 2)
                : 0,
        ];
    }

    /**
     * List all active files for a user.
     */
    public function listFiles(User $user): array
    {
        $files = UserFile::where('user_id', $user->id)
            ->whereNull('deleted_at')
            ->with('physicalFile')
            ->orderBy('uploaded_at', 'desc')
            ->get();

        return $files->map(function ($userFile) {
            return $this->formatFile($userFile, $userFile->physicalFile);
        })->toArray();
    }

    /**
     * Format a file record for API response.
     */
    private function formatFile(UserFile $userFile, PhysicalFile $physicalFile): array
    {
        return [
            'id'          => $userFile->id,
            'file_name'   => $userFile->file_name,
            'file_size'   => $physicalFile->file_size,
            'file_size_mb' => round($physicalFile->file_size / 1048576, 4),
            'file_hash'   => $physicalFile->file_hash,
            'uploaded_at' => $userFile->uploaded_at->toISOString(),
        ];
    }
}
