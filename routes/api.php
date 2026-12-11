<?php

use App\Http\Controllers\Api\SwaggerController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\MedicalScanApiController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Swagger / OpenAPI 3.0 Documentation (Public)
|--------------------------------------------------------------------------
*/
Route::get('/docs', [SwaggerController::class, 'docs'])->name('api.docs');
Route::get('/openapi.json', [SwaggerController::class, 'openapiJson'])->name('api.openapi');

/*
|--------------------------------------------------------------------------
| External Integration REST API v1
|--------------------------------------------------------------------------
*/
Route::prefix('v1')
    ->name('api.v1.')
    ->middleware(['throttle:hyu-api'])
    ->group(function () {
        // Exchange API Key (X-API-Key or body.api_key) for a time-limited Bearer JWT
        Route::post('/auth/token', [AuthController::class, 'token'])->name('auth.token');

        // All resource endpoints require a valid, non-expired Authorization: Bearer <jwt>
        Route::middleware(['jwt.auth'])->group(function () {
            Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
            Route::post('/auth/refresh', [AuthController::class, 'refresh'])->name('auth.refresh');

            Route::get('/health', [MedicalScanApiController::class, 'health'])->name('health');
            Route::get('/worklist', [MedicalScanApiController::class, 'worklist'])->name('worklist');

            Route::get('/scans', [MedicalScanApiController::class, 'index'])->name('scans.index');
            Route::post('/scans', [MedicalScanApiController::class, 'store'])->name('scans.store');
            Route::get('/scans/{identifier}', [MedicalScanApiController::class, 'show'])->name('scans.show');
            Route::match(['put', 'patch'], '/scans/{identifier}', [MedicalScanApiController::class, 'update'])->name('scans.update');
            Route::match(['put', 'patch'], '/scans/{identifier}/diagnosis', [MedicalScanApiController::class, 'updateDiagnosis'])->name('scans.diagnosis');
            Route::delete('/scans/{identifier}', [MedicalScanApiController::class, 'destroy'])->name('scans.destroy');
            Route::get('/scans/{identifier}/tags', [MedicalScanApiController::class, 'tags'])->name('scans.tags');
            Route::get('/scans/{identifier}/dicom-file', [MedicalScanApiController::class, 'downloadDicom'])->name('scans.dicom-file');
        });
    });
