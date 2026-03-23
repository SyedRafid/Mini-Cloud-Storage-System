<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\FileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class FileController extends Controller
{
    public function __construct(private readonly FileService $fileService) {}

    /**
     * POST /users/{user_id}/files
     * Upload a file record for a user.
     */
    public function upload(Request $request, int $userId): JsonResponse
    {
        $user = User::find($userId);
        if (!$user) {
            return $this->error('User not found.', 404);
        }

        try {
            $validated = $request->validate([
                'file_name' => 'required|string|max:255',
                'file_size' => 'required|integer|min:1',
                'file_hash' => 'required|string|size:64', // SHA-256 hex string
            ]);
        } catch (ValidationException $e) {
            return $this->error('Validation failed.', 422, $e->errors());
        }

        try {
            $result = $this->fileService->upload(
                $user,
                $validated['file_name'],
                $validated['file_size'],
                $validated['file_hash'],
            );

            $message = $result['is_duplicate']
                ? 'File uploaded successfully. Duplicate detected — no additional storage consumed.'
                : 'File uploaded successfully.';

            return $this->success($result['file'], $message, 201);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /**
     * DELETE /users/{user_id}/files/{file_id}
     * Soft-delete a user's file and free storage.
     */
    public function delete(int $userId, int $fileId): JsonResponse
    {
        $user = User::find($userId);
        if (!$user) {
            return $this->error('User not found.', 404);
        }

        try {
            $this->fileService->delete($user, $fileId);
            return $this->success(null, 'File deleted successfully.');
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), $e->getCode() ?: 500);
        }
    }

    /**
     * GET /users/{user_id}/storage-summary
     * Return quota usage summary for a user.
     */
    public function storageSummary(int $userId): JsonResponse
    {
        $user = User::find($userId);
        if (!$user) {
            return $this->error('User not found.', 404);
        }

        $summary = $this->fileService->storageSummary($user);
        return $this->success($summary, 'Storage summary retrieved.');
    }

    /**
     * GET /users/{user_id}/files
     * List all active files for a user.
     */
    public function listFiles(int $userId): JsonResponse
    {
        $user = User::find($userId);
        if (!$user) {
            return $this->error('User not found.', 404);
        }

        $files = $this->fileService->listFiles($user);
        return $this->success($files, 'Files retrieved successfully.');
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function success(mixed $data, string $message, int $status = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    private function error(string $message, int $status = 400, mixed $errors = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors'  => $errors,
        ], $status);
    }
}
