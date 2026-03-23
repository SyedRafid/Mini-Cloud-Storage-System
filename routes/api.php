<?php

use App\Http\Controllers\Api\FileController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mini Cloud Storage - API Routes
|--------------------------------------------------------------------------
|
| All routes are prefixed with /api (configured in bootstrap/app.php)
| No authentication required per assignment spec.
|
*/

Route::prefix('users/{user_id}')->group(function () {

    // Upload a file
    Route::post('/files', [FileController::class, 'upload']);

    // Delete a file
    Route::delete('/files/{file_id}', [FileController::class, 'delete']);

    // Storage summary
    Route::get('/storage-summary', [FileController::class, 'storageSummary']);

    // List all active files
    Route::get('/files', [FileController::class, 'listFiles']);
});
