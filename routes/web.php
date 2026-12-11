<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\PatientScanController;
use App\Http\Controllers\GlossaryController;
use App\Http\Controllers\McuImportController;
use App\Http\Controllers\SystemHealthController;

// Halaman Start Screen & System Readiness Center
Route::get('/start', [SystemHealthController::class, 'index'])->name('system.start');
Route::get('/api/system/status', [SystemHealthController::class, 'status'])->name('system.status');
Route::post('/api/system/dicom/toggle', [SystemHealthController::class, 'toggleDicom'])->name('system.dicom.toggle')->middleware('throttle:20,1');
Route::post('/api/system/dicom/ping', [SystemHealthController::class, 'pingDicom'])->name('system.dicom.ping')->middleware('throttle:20,1');

// Halaman utama Dashboard Pasien & Viewer
Route::get('/', [PatientScanController::class, 'index'])->name('home');

// Endpoint Import Excel MCU (preview, template, dan batch import) dengan rate limiting
Route::middleware(['throttle:30,1'])->group(function () {
    Route::post('/worklist/excel/preview', [McuImportController::class, 'preview'])->name('worklist.excel.preview');
    Route::get('/worklist/excel/template', [McuImportController::class, 'template'])->name('worklist.excel.template');
    Route::post('/worklist/import', [McuImportController::class, 'importBatch'])->name('worklist.import');
    Route::post('/mcu/import-preview', [McuImportController::class, 'preview'])->name('mcu.import.preview');
    Route::get('/mcu/import-template', [McuImportController::class, 'template'])->name('mcu.import.template');
});

// Halaman Glosarium Singkatan & Istilah Teknis
Route::get('/glosarium', [GlossaryController::class, 'index'])->name('glossary.index');


// URL /scans akan memanggil fungsi 'index' di PatientScanController
Route::get('/scans', [PatientScanController::class, 'index'])->name('scans.index');
Route::post('/scans', [PatientScanController::class, 'store'])->name('scans.store')->middleware('throttle:30,1');
Route::delete('/scans/{id}', [PatientScanController::class, 'destroy'])->name('scans.destroy');

// URL /scans/{id} akan memanggil fungsi 'show' di PatientScanController (Viewer)
Route::get('/scans/{id}', [PatientScanController::class, 'show'])->name('scans.show');

// Endpoint: lakukan / simulasi pemeriksaan rontgen (ubah status siap_rontgen → rontgen_selesai)
Route::post('/scans/{id}/perform-exam', [PatientScanController::class, 'performExam'])->name('scans.perform-exam');

// Endpoint simpan catatan diagnosa / ekspertise radiolog
Route::post('/scans/{id}/diagnosis', [PatientScanController::class, 'saveDiagnosis'])->name('scans.diagnosis')->middleware('throttle:30,1');

// Endpoint untuk memproses filter denoising via Python
Route::post('/scans/{id}/denoise', [PatientScanController::class, 'runDenoise'])->name('scans.denoise')->middleware('throttle:15,1');
Route::post('/scans/{id}/benchmark', [PatientScanController::class, 'runBenchmark'])->name('scans.benchmark')->middleware('throttle:15,1');

// Endpoint untuk memicu simulasi transmisi DICOM C-STORE dari mesin Fujifilm
Route::post('/scans/simulate-fuji', [PatientScanController::class, 'simulateFuji'])->name('scans.simulate-fuji')->middleware('throttle:10,1');
Route::post('/scans/simulate-usg-cine', [PatientScanController::class, 'simulateUsgCine'])->name('scans.simulate-usg-cine')->middleware('throttle:10,1');
Route::post('/scans/import-dicom', [PatientScanController::class, 'importDicomFile'])->name('scans.import-dicom')->middleware('throttle:30,1');
Route::get('/api/scans/{id}/cine-frames', [PatientScanController::class, 'getCineFrames'])->name('scans.cine-frames')->middleware('throttle:60,1');

// Endpoint API Modality Worklist JSON (antrian rontgen)
Route::get('/api/worklist', [PatientScanController::class, 'getWorklistJson'])->name('scans.worklist')->middleware('throttle:60,1');
Route::get('/api/scans/{id}/dicom', [PatientScanController::class, 'getDicom'])->name('scans.dicom')->middleware('throttle:60,1');

// Endpoint Inspeksi DICOM Tags & Unduh File DICOM (.dcm)
Route::get('/scans/{id}/tags', [PatientScanController::class, 'dicomTags'])->name('scans.tags')->middleware('throttle:60,1');
Route::get('/scans/{id}/download-dcm', [PatientScanController::class, 'downloadDicom'])->name('scans.download-dcm')->middleware('throttle:20,1');
Route::get('/scans/{id}/download-mp4', [PatientScanController::class, 'downloadMp4'])->name('scans.download-mp4')->middleware('throttle:30,1');

// Endpoint Konfigurasi DICOM Node (AE Title, Port, Target Modality)
Route::post('/settings/dicom-node', [PatientScanController::class, 'updateDicomNode'])->name('settings.dicom-node')->middleware('throttle:10,1');
