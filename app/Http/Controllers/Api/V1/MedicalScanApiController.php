<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\MedicalScanResource;
use App\Models\MedicalScan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MedicalScanApiController extends Controller
{
    private const VALID_STATUSES = [
        'antrian_pendaftaran',
        'siap_rontgen',
        'rontgen_selesai',
        'selesai_diagnosa',
    ];

    /**
     * Health check endpoint for external integrators.
     */
    public function health(): JsonResponse
    {
        $dbConnected = false;
        $scansCount  = 0;

        try {
            DB::connection()->getPdo();
            $dbConnected = true;
            $scansCount  = MedicalScan::count();
        } catch (\Throwable $e) {
            $dbConnected = false;
        }

        $dicomPort   = (int) env('DICOM_PORT', 4242);
        $dicomOnline = false;
        $fp          = @fsockopen('127.0.0.1', $dicomPort, $errno, $errstr, 0.25);
        if (is_resource($fp)) {
            $dicomOnline = true;
            fclose($fp);
        }

        return response()->json([
            'status'       => $dbConnected ? 'ok' : 'degraded',
            'service'      => 'Hyu PACS & MCU Integration API',
            'version'      => 'v1',
            'timestamp'    => now()->toIso8601String(),
            'database'     => [
                'connected'   => $dbConnected,
                'scans_count' => $scansCount,
            ],
            'dicom_server' => [
                'online'   => $dicomOnline,
                'port'     => $dicomPort,
                'ae_title' => env('DICOM_AE_TITLE', 'HYU_PACS'),
            ],
        ], $dbConnected ? 200 : 503);
    }

    /**
     * List medical scans with pagination, filtering, and incremental sync support.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->queryScans($request);
    }

    /**
     * List pending Modality Worklist orders (defaults to mcu_status = siap_rontgen).
     */
    public function worklist(Request $request): JsonResponse
    {
        return $this->queryScans($request, 'siap_rontgen');
    }

    /**
     * Create a new MCU / radiology order in Hyu PACS.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'patient_name'      => 'required|string|max:255',
            'patient_id'        => 'nullable|string|max:100',
            'accession_number'  => 'nullable|string|max:100|unique:medical_scans,accession_number',
            'gender'            => 'nullable|string|in:L,P',
            'birth_date'        => 'nullable|date',
            'age'               => 'nullable|integer|min:0|max:150',
            'modality'          => 'required|string|max:100',
            'study_description' => 'nullable|string|max:255',
            'station_name'      => 'nullable|string|max:100',
            'mcu_status'        => ['nullable', 'string', Rule::in(self::VALID_STATUSES)],
            'order_notes'       => 'nullable|string|max:5000',
        ]);

        $patientId   = !empty($validated['patient_id']) ? trim($validated['patient_id']) : $this->generateUniquePatientId();
        $accessionNo = !empty($validated['accession_number']) ? trim($validated['accession_number']) : $this->generateUniqueAccessionNumber();

        $scan = MedicalScan::create([
            'patient_id'        => $patientId,
            'accession_number'  => $accessionNo,
            'patient_name'      => trim($validated['patient_name']),
            'gender'            => $validated['gender'] ?? 'L',
            'birth_date'        => $validated['birth_date'] ?? null,
            'age'               => $validated['age'] ?? null,
            'modality'          => trim($validated['modality']),
            'study_description' => !empty($validated['study_description']) ? trim($validated['study_description']) : trim($validated['modality']),
            'station_name'      => $validated['station_name'] ?? null,
            'mcu_status'        => $validated['mcu_status'] ?? 'siap_rontgen',
            'order_notes'       => $validated['order_notes'] ?? 'Order created via Hyu External API v1',
        ]);

        return response()->json([
            'status'  => 'success',
            'message' => 'Medical scan order created successfully.',
            'data'    => (new MedicalScanResource($scan))->resolve($request),
        ], 201);
    }

    /**
     * Get full scan details, image/cine URLs, and DICOM tag summary by ID or Accession Number.
     */
    public function show(Request $request, string $identifier): JsonResponse
    {
        $scan = $this->resolveScan($identifier);

        $extra = [
            'cine_frames' => $this->resolveCineFrames($scan),
            'dicom_tags'  => $this->buildDicomTags($scan),
        ];

        return response()->json([
            'status' => 'success',
            'data'   => (new MedicalScanResource($scan, $extra))->resolve($request),
        ]);
    }

    /**
     * Update an existing scan or worklist order by ID or Accession Number.
     */
    public function update(Request $request, string $identifier): JsonResponse
    {
        $scan = $this->resolveScan($identifier);

        $validated = $request->validate([
            'patient_name'      => 'sometimes|required|string|max:255',
            'patient_id'        => 'sometimes|nullable|string|max:100',
            'accession_number'  => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('medical_scans', 'accession_number')->ignore($scan->id)],
            'gender'            => 'sometimes|nullable|string|in:L,P',
            'birth_date'        => 'sometimes|nullable|date',
            'age'               => 'sometimes|nullable|integer|min:0|max:150',
            'modality'          => 'sometimes|required|string|max:100',
            'study_description' => 'sometimes|nullable|string|max:255',
            'station_name'      => 'sometimes|nullable|string|max:100',
            'mcu_status'        => ['sometimes', 'string', Rule::in(self::VALID_STATUSES)],
            'doctor_name'       => 'sometimes|nullable|string|max:100',
            'diagnosis_notes'   => 'sometimes|nullable|string|max:10000',
            'order_notes'       => 'sometimes|nullable|string|max:5000',
        ]);

        if (array_key_exists('diagnosis_notes', $validated) && $validated['diagnosis_notes'] !== null) {
            $validated['diagnosis_notes'] = strip_tags($validated['diagnosis_notes']);
        }

        $scan->update($validated);
        $scan->refresh();

        return response()->json([
            'status'  => 'success',
            'message' => 'Medical scan updated successfully.',
            'data'    => (new MedicalScanResource($scan))->resolve($request),
        ]);
    }

    /**
     * Submit or update radiologist diagnosis notes and mark status as selesai_diagnosa.
     */
    public function updateDiagnosis(Request $request, string $identifier): JsonResponse
    {
        $scan = $this->resolveScan($identifier);

        $validated = $request->validate([
            'diagnosis_notes' => 'required|string|max:10000',
            'doctor_name'     => 'nullable|string|max:100|regex:/^[A-Za-z0-9_\-\.\s,]+$/',
        ]);

        $scan->update([
            'diagnosis_notes' => strip_tags($validated['diagnosis_notes']),
            'doctor_name'     => !empty($validated['doctor_name'])
                ? trim($validated['doctor_name'])
                : ($scan->doctor_name ?: 'dr. Radiolog Sp.Rad'),
            'mcu_status'      => 'selesai_diagnosa',
        ]);
        $scan->refresh();

        return response()->json([
            'status'  => 'success',
            'message' => 'Diagnosis saved successfully.',
            'data'    => (new MedicalScanResource($scan))->resolve($request),
        ]);
    }

    /**
     * Delete or cancel a scan/order by ID or Accession Number.
     */
    public function destroy(string $identifier): JsonResponse
    {
        $scan      = $this->resolveScan($identifier);
        $deletedId = $scan->id;
        $accession = $scan->accession_number;

        $scan->delete();

        return response()->json([
            'status'  => 'success',
            'message' => 'Medical scan deleted successfully.',
            'deleted' => [
                'id'               => $deletedId,
                'accession_number' => $accession,
            ],
        ]);
    }

    /**
     * Return NEMA DICOM tag metadata for a scan.
     */
    public function tags(string $identifier): JsonResponse
    {
        $scan = $this->resolveScan($identifier);

        return response()->json([
            'status'           => 'success',
            'scan_id'          => $scan->id,
            'accession_number' => $scan->accession_number,
            'tags'             => $this->buildDicomTags($scan),
        ]);
    }

    /**
     * Stream/download the raw .dcm file with strict path validation.
     */
    public function downloadDicom(string $identifier): BinaryFileResponse|JsonResponse
    {
        $scan = $this->resolveScan($identifier);

        $hasExamined = ($scan->mcu_status !== 'siap_rontgen')
            && (!empty($scan->dicom_raw_path) || !empty($scan->preview_image_path));

        if (!$hasExamined || empty($scan->dicom_raw_path)) {
            return response()->json([
                'status'  => 'error',
                'message' => 'DICOM file is not available because the examination has not been completed.',
            ], 404);
        }

        $rawPath = $scan->dicom_raw_path;
        if (str_contains($rawPath, '..')) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Forbidden file path.',
            ], 403);
        }

        $cleanRel   = ltrim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $rawPath), DIRECTORY_SEPARATOR);
        $candidates = [
            storage_path('app' . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . $cleanRel),
            base_path($cleanRel),
        ];

        $targetFile  = null;
        $baseReal    = realpath(base_path());
        $storageReal = realpath(storage_path());

        foreach ($candidates as $cand) {
            if (file_exists($cand) && is_file($cand)) {
                $real = realpath($cand);
                if ($real && (($baseReal && str_starts_with($real, $baseReal)) || ($storageReal && str_starts_with($real, $storageReal)))) {
                    $targetFile = $real;
                    break;
                }
            }
        }

        if (!$targetFile) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Raw DICOM file was not found on disk.',
            ], 404);
        }

        $cleanPid = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $scan->patient_id) ?: 'PASIEN';
        $cleanAcc = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $scan->accession_number) ?: 'ACC';
        $filename = "DICOM_{$cleanPid}_{$cleanAcc}.dcm";

        return response()->download($targetFile, $filename, [
            'Content-Type' => 'application/dicom',
        ]);
    }

    private function queryScans(Request $request, ?string $defaultStatus = null): JsonResponse
    {
        $validated = $request->validate([
            'patient_id'       => 'nullable|string|max:100',
            'accession_number' => 'nullable|string|max:100',
            'mcu_status'       => ['nullable', 'string', Rule::in(self::VALID_STATUSES)],
            'modality'         => 'nullable|string|max:100',
            'station_name'     => 'nullable|string|max:100',
            'date_from'        => 'nullable|date',
            'date_to'          => 'nullable|date',
            'updated_since'    => 'nullable|date',
            'q'                => 'nullable|string|max:150',
            'sort_by'          => 'nullable|string|in:id,created_at,updated_at,patient_name',
            'sort_dir'         => 'nullable|string|in:asc,desc',
            'per_page'         => 'nullable|integer|min:1|max:' . (int) config('hyu_api.max_per_page', 100),
            'page'             => 'nullable|integer|min:1',
        ]);

        $query = MedicalScan::query();

        $status = $validated['mcu_status'] ?? $defaultStatus;
        if ($status !== null) {
            $query->where('mcu_status', $status);
        }

        if (!empty($validated['patient_id'])) {
            $query->where('patient_id', trim($validated['patient_id']));
        }
        if (!empty($validated['accession_number'])) {
            $query->where('accession_number', trim($validated['accession_number']));
        }
        if (!empty($validated['modality'])) {
            $query->where('modality', 'like', '%' . trim($validated['modality']) . '%');
        }
        if (!empty($validated['station_name'])) {
            $query->where('station_name', 'like', '%' . trim($validated['station_name']) . '%');
        }
        if (!empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', Carbon::parse($validated['date_from'])->toDateString());
        }
        if (!empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', Carbon::parse($validated['date_to'])->toDateString());
        }
        if (!empty($validated['updated_since'])) {
            $query->where('updated_at', '>=', Carbon::parse($validated['updated_since'])->utc()->toDateTimeString());
        }
        if (!empty($validated['q'])) {
            $term = trim($validated['q']);
            $query->where(function (Builder $sub) use ($term) {
                $sub->where('patient_name', 'like', "%{$term}%")
                    ->orWhere('patient_id', 'like', "%{$term}%")
                    ->orWhere('accession_number', 'like', "%{$term}%")
                    ->orWhere('study_description', 'like', "%{$term}%");
            });
        }

        $sortBy  = $validated['sort_by'] ?? 'id';
        $sortDir = $validated['sort_dir'] ?? 'desc';
        $perPage = (int) ($validated['per_page'] ?? config('hyu_api.default_per_page', 20));

        $paginator = $query->orderBy($sortBy, $sortDir)->paginate($perPage);
        $items     = $paginator->getCollection()
            ->map(fn (MedicalScan $scan) => (new MedicalScanResource($scan))->resolve($request))
            ->values();

        return response()->json([
            'status' => 'success',
            'data'   => $items,
            'meta'   => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
                'from'         => $paginator->firstItem(),
                'to'           => $paginator->lastItem(),
            ],
            'links'  => [
                'first' => $paginator->url(1),
                'last'  => $paginator->url($paginator->lastPage()),
                'prev'  => $paginator->previousPageUrl(),
                'next'  => $paginator->nextPageUrl(),
            ],
        ]);
    }

    private function resolveScan(string $identifier): MedicalScan
    {
        if (ctype_digit($identifier)) {
            $byId = MedicalScan::find((int) $identifier);
            if ($byId) {
                return $byId;
            }
        }

        return MedicalScan::where('accession_number', $identifier)->firstOrFail();
    }

    private function generateUniquePatientId(): string
    {
        $seq = (MedicalScan::max('id') ?: 0) + 1;
        do {
            $candidate = 'CDC-' . str_pad((string) $seq, 5, '0', STR_PAD_LEFT);
            $seq++;
        } while (MedicalScan::where('patient_id', $candidate)->exists());

        return $candidate;
    }

    private function generateUniqueAccessionNumber(): string
    {
        $seq    = (MedicalScan::max('id') ?: 0) + 1;
        $prefix = 'ACC-' . date('Ymd') . '-';

        for ($i = 0; $i < 20; $i++) {
            $candidate = $prefix . str_pad((string) ($seq + $i), 3, '0', STR_PAD_LEFT);
            if (!MedicalScan::where('accession_number', $candidate)->exists()) {
                return $candidate;
            }
        }

        return $prefix . strtoupper(Str::random(6));
    }

    /**
     * @return array<int, string>
     */
    private function resolveCineFrames(MedicalScan $scan): array
    {
        if (!$scan->is_cine || empty($scan->cine_frames_dir)) {
            return [];
        }

        $framesPath = public_path($scan->cine_frames_dir);
        if (!is_dir($framesPath)) {
            return [];
        }

        $files = glob($framesPath . DIRECTORY_SEPARATOR . '*.jpg');
        if (!$files) {
            return [];
        }

        sort($files);

        return array_map(
            fn (string $file) => asset(trim($scan->cine_frames_dir, '/') . '/' . basename($file)),
            $files
        );
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function buildDicomTags(MedicalScan $scan): array
    {
        return [
            [
                'group'       => '0010',
                'element'     => '0010',
                'vr'          => 'PN',
                'description' => "Patient's Name",
                'value'       => strtoupper((string) $scan->patient_name),
            ],
            [
                'group'       => '0010',
                'element'     => '0020',
                'vr'          => 'LO',
                'description' => 'Patient ID (MRN)',
                'value'       => $scan->patient_id ?: 'CDC-' . str_pad((string) $scan->id, 5, '0', STR_PAD_LEFT),
            ],
            [
                'group'       => '0010',
                'element'     => '0040',
                'vr'          => 'CS',
                'description' => "Patient's Sex",
                'value'       => $scan->gender === 'P' ? 'F' : 'M',
            ],
            [
                'group'       => '0010',
                'element'     => '1010',
                'vr'          => 'AS',
                'description' => "Patient's Age",
                'value'       => ($scan->age ?? 30) . 'Y',
            ],
            [
                'group'       => '0008',
                'element'     => '0050',
                'vr'          => 'SH',
                'description' => 'Accession Number',
                'value'       => $scan->accession_number ?: 'ACC-' . date('Ymd') . '-' . str_pad((string) $scan->id, 3, '0', STR_PAD_LEFT),
            ],
            [
                'group'       => '0008',
                'element'     => '0060',
                'vr'          => 'CS',
                'description' => 'Modality',
                'value'       => str_contains(strtoupper((string) $scan->modality), 'USG') ? 'US' : 'DX',
            ],
            [
                'group'       => '0008',
                'element'     => '1030',
                'vr'          => 'LO',
                'description' => 'Study Description',
                'value'       => (string) ($scan->study_description ?: $scan->modality),
            ],
            [
                'group'       => '0008',
                'element'     => '1010',
                'vr'          => 'SH',
                'description' => 'Station Name',
                'value'       => (string) ($scan->station_name ?: 'FUJIFILM_FDR_01'),
            ],
            [
                'group'       => '0020',
                'element'     => '000D',
                'vr'          => 'UI',
                'description' => 'Study Instance UID',
                'value'       => (string) ($scan->study_instance_uid ?: '1.2.826.0.1.3680043.8.498.' . $scan->id),
            ],
            [
                'group'       => '0008',
                'element'     => '0018',
                'vr'          => 'UI',
                'description' => 'SOP Instance UID',
                'value'       => (string) ($scan->sop_instance_uid ?: '1.2.826.0.1.3680043.8.498.1.' . $scan->id),
            ],
        ];
    }
}

