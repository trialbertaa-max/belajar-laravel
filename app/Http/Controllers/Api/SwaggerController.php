<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SwaggerController extends Controller
{
    /**
     * Render interactive Swagger UI page.
     */
    public function docs(): View
    {
        return view('api.swagger', [
            'specUrl' => route('api.openapi'),
            'appName' => config('app.name', 'Hyu PACS & MCU Workstation'),
        ]);
    }

    /**
     * Return OpenAPI 3.0.3 specification JSON for Hyu External API v1.
     */
    public function openapiJson(Request $request): JsonResponse
    {
        $serverUrl = rtrim($request->getSchemeAndHttpHost(), '/');

        $spec = [
            'openapi' => '3.0.3',
            'info'    => [
                'title'       => 'Hyu PACS & MCU Integration API',
                'version'     => '1.0.0',
                'description' => "REST API for integrating external applications (SIMRS, HIS, RIS, LIS, Teleradiology) with Hyu PACS & MCU Workstation.\n\n"
                    . "### Authentication (JWT Bearer Flow)\n"
                    . "1. Call `POST /api/v1/auth/token` with your API key (`X-API-Key` header or JSON `api_key` body) to obtain a short-lived HS256 JWT (`expires_in` seconds, configured by `HYU_JWT_TTL`).\n"
                    . "2. Click **Authorize -> BearerAuth** and paste the `access_token` (sent as `Authorization: Bearer <jwt>` on all `/api/v1/*` requests).\n\n"
                    . "### Dual Identifiers\n"
                    . "Scan endpoints accept either Hyu's numeric `id` (e.g. `12`) or `accession_number` (e.g. `ACC-20261208-001`).",
            ],
            'servers' => [
                [
                    'url'         => $serverUrl,
                    'description' => 'Current Hyu PACS Server',
                ],
            ],
            'security' => [
                ['BearerAuth' => []],
            ],
            'tags' => [
                ['name' => 'Auth', 'description' => 'Authenticate with API key to obtain or refresh short-lived Bearer JWT tokens'],
                ['name' => 'System', 'description' => 'Connectivity & PACS server health'],
                ['name' => 'Worklist', 'description' => 'Pending Modality Worklist queue'],
                ['name' => 'Scans', 'description' => 'Full CRUD for patient scans, diagnoses, DICOM tags, and raw .dcm downloads'],
            ],
            'paths' => [
                '/api/v1/auth/token' => [
                    'post' => [
                        'tags'        => ['Auth'],
                        'summary'     => 'Authenticate and obtain a Bearer JWT',
                        'description' => 'Exchange a configured API key (`X-API-Key` header or JSON `api_key`) for a time-limited HS256 JWT access token.',
                        'security'    => [
                            ['ApiKeyAuth' => []],
                            new \stdClass(),
                        ],
                        'requestBody' => [
                            'required' => false,
                            'content'  => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/TokenRequest'],
                                ],
                            ],
                        ],
                        'responses'   => [
                            '200' => [
                                'description' => 'JWT issued',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/TokenResponse'],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '503' => ['description' => 'HYU_API_KEYS not configured'],
                        ],
                    ],
                ],
                '/api/v1/auth/me' => [
                    'get' => [
                        'tags'        => ['Auth'],
                        'summary'     => 'Inspect active JWT claims',
                        'description' => 'Returns subject, issuer, token ID, issued_at, and expires_at for the current Bearer JWT.',
                        'responses'   => [
                            '200' => [
                                'description' => 'Token claims',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/TokenClaimsResponse'],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        ],
                    ],
                ],
                '/api/v1/auth/refresh' => [
                    'post' => [
                        'tags'        => ['Auth'],
                        'summary'     => 'Refresh active Bearer JWT',
                        'description' => 'Issues a fresh Bearer JWT with a renewed expiration window for an active, non-expired token.',
                        'responses'   => [
                            '200' => [
                                'description' => 'Refreshed JWT issued',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/TokenResponse'],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                        ],
                    ],
                ],
                '/api/v1/health' => [
                    'get' => [
                        'tags'        => ['System'],
                        'summary'     => 'API & PACS health check',
                        'description' => 'Verify API key authentication, database connectivity, and DICOM C-STORE/MWL server status.',
                        'responses'   => [
                            '200' => [
                                'description' => 'System healthy',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/HealthResponse'],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '503' => ['description' => 'Database degraded or API keys not configured'],
                        ],
                    ],
                ],
                '/api/v1/worklist' => [
                    'get' => [
                        'tags'        => ['Worklist'],
                        'summary'     => 'List pending Modality Worklist orders',
                        'description' => 'Returns paginated orders defaulting to `mcu_status = siap_rontgen`. Supports the same filters and pagination parameters as `/api/v1/scans`.',
                        'parameters'  => $this->listQueryParameters(),
                        'responses'   => [
                            '200' => ['$ref' => '#/components/responses/PaginatedScans'],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '422' => ['$ref' => '#/components/responses/ValidationError'],
                        ],
                    ],
                ],
                '/api/v1/scans' => [
                    'get' => [
                        'tags'        => ['Scans'],
                        'summary'     => 'List medical scans & orders',
                        'description' => 'Retrieve paginated patient scans with filtering by patient ID, accession number, status, modality, date range, incremental `updated_since`, and full-text search.',
                        'parameters'  => $this->listQueryParameters(),
                        'responses'   => [
                            '200' => ['$ref' => '#/components/responses/PaginatedScans'],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '422' => ['$ref' => '#/components/responses/ValidationError'],
                        ],
                    ],
                    'post' => [
                        'tags'        => ['Scans'],
                        'summary'     => 'Create a new MCU / radiology order',
                        'description' => 'Registers a new patient scan order in Hyu PACS (defaults to `mcu_status = siap_rontgen` so modalities can query it via DICOM Modality Worklist).',
                        'requestBody' => [
                            'required' => true,
                            'content'  => [
                                'application/json' => [
                                    'schema' => ['$ref' => '#/components/schemas/CreateScanRequest'],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => [
                                'description' => 'Order created',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/SingleScanResponse'],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '422' => ['$ref' => '#/components/responses/ValidationError'],
                        ],
                    ],
                ],
                '/api/v1/scans/{identifier}' => [
                    'get' => [
                        'tags'        => ['Scans'],
                        'summary'     => 'Get scan details by ID or Accession Number',
                        'description' => 'Returns full patient metadata, diagnosis, full image/cine URLs, cine frame URLs, and NEMA DICOM tags.',
                        'parameters'  => [$this->identifierParam()],
                        'responses'   => [
                            '200' => [
                                'description' => 'Scan details',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/SingleScanDetailResponse'],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '404' => ['$ref' => '#/components/responses/NotFound'],
                        ],
                    ],
                    'put' => $this->updateScanOperation('Update scan / order (full or partial)'),
                    'patch' => $this->updateScanOperation('Partially update scan / order'),
                    'delete' => [
                        'tags'       => ['Scans'],
                        'summary'    => 'Delete or cancel a scan / order',
                        'parameters' => [$this->identifierParam()],
                        'responses'  => [
                            '200' => [
                                'description' => 'Deleted',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => [
                                            'type'       => 'object',
                                            'properties' => [
                                                'status'  => ['type' => 'string', 'example' => 'success'],
                                                'message' => ['type' => 'string', 'example' => 'Medical scan deleted successfully.'],
                                                'deleted' => [
                                                    'type'       => 'object',
                                                    'properties' => [
                                                        'id'               => ['type' => 'integer', 'example' => 12],
                                                        'accession_number' => ['type' => 'string', 'example' => 'ACC-20261208-012'],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '404' => ['$ref' => '#/components/responses/NotFound'],
                        ],
                    ],
                ],
                '/api/v1/scans/{identifier}/diagnosis' => [
                    'put'   => $this->diagnosisOperation(),
                    'patch' => $this->diagnosisOperation(),
                ],
                '/api/v1/scans/{identifier}/tags' => [
                    'get' => [
                        'tags'       => ['Scans'],
                        'summary'    => 'Get NEMA DICOM tag metadata',
                        'parameters' => [$this->identifierParam()],
                        'responses'  => [
                            '200' => [
                                'description' => 'DICOM tags list',
                                'content'     => [
                                    'application/json' => [
                                        'schema' => [
                                            'type'       => 'object',
                                            'properties' => [
                                                'status'           => ['type' => 'string', 'example' => 'success'],
                                                'scan_id'          => ['type' => 'integer', 'example' => 1],
                                                'accession_number' => ['type' => 'string', 'example' => 'ACC-20261208-001'],
                                                'tags'             => [
                                                    'type'  => 'array',
                                                    'items' => ['$ref' => '#/components/schemas/DicomTag'],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '404' => ['$ref' => '#/components/responses/NotFound'],
                        ],
                    ],
                ],
                '/api/v1/scans/{identifier}/dicom-file' => [
                    'get' => [
                        'tags'        => ['Scans'],
                        'summary'     => 'Download raw DICOM (.dcm) file',
                        'description' => 'Streams the archived raw DICOM file (`application/dicom`) for completed examinations.',
                        'parameters'  => [$this->identifierParam()],
                        'responses'   => [
                            '200' => [
                                'description' => 'Binary DICOM (.dcm) file stream',
                                'content'     => [
                                    'application/dicom' => [
                                        'schema' => ['type' => 'string', 'format' => 'binary'],
                                    ],
                                ],
                            ],
                            '401' => ['$ref' => '#/components/responses/Unauthorized'],
                            '404' => ['$ref' => '#/components/responses/NotFound'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerAuth' => [
                        'type'         => 'http',
                        'scheme'       => 'bearer',
                        'bearerFormat' => 'JWT',
                        'description'  => 'Short-lived HS256 JWT obtained from POST /api/v1/auth/token',
                    ],
                    'ApiKeyAuth' => [
                        'type'        => 'apiKey',
                        'in'          => 'header',
                        'name'        => 'X-API-Key',
                        'description' => 'API key configured in HYU_API_KEYS (used only at POST /api/v1/auth/token)',
                    ],
                ],
                'responses' => [
                    'Unauthorized' => [
                        'description' => 'Missing or invalid API key',
                        'content'     => [
                            'application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/ErrorResponse'],
                            ],
                        ],
                    ],
                    'NotFound' => [
                        'description' => 'Resource not found',
                        'content'     => [
                            'application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/ErrorResponse'],
                            ],
                        ],
                    ],
                    'ValidationError' => [
                        'description' => 'Validation failed (422)',
                        'content'     => [
                            'application/json' => [
                                'schema' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'message' => ['type' => 'string'],
                                        'errors'  => ['type' => 'object'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'PaginatedScans' => [
                        'description' => 'Paginated list of medical scans',
                        'content'     => [
                            'application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/PaginatedScansResponse'],
                            ],
                        ],
                    ],
                ],
                'schemas' => [
                    'TokenRequest' => [
                        'type'       => 'object',
                        'properties' => [
                            'api_key'   => ['type' => 'string', 'nullable' => true, 'description' => 'Optional if X-API-Key header is provided', 'example' => 'hyu_live_...'],
                            'client_id' => ['type' => 'string', 'nullable' => true, 'description' => 'Optional client identifier stored as JWT sub claim', 'example' => 'simrs-prod'],
                        ],
                    ],
                    'TokenResponse' => [
                        'type'       => 'object',
                        'properties' => [
                            'status'       => ['type' => 'string', 'example' => 'success'],
                            'token_type'   => ['type' => 'string', 'example' => 'Bearer'],
                            'access_token' => ['type' => 'string', 'example' => 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9...'],
                            'expires_in'   => ['type' => 'integer', 'example' => 3600],
                            'expires_at'   => ['type' => 'string', 'format' => 'date-time'],
                            'subject'      => ['type' => 'string', 'example' => 'simrs-prod'],
                        ],
                    ],
                    'TokenClaimsResponse' => [
                        'type'       => 'object',
                        'properties' => [
                            'status'     => ['type' => 'string', 'example' => 'success'],
                            'subject'    => ['type' => 'string', 'example' => 'simrs-prod'],
                            'issuer'     => ['type' => 'string', 'example' => 'http://127.0.0.1:8000'],
                            'token_id'   => ['type' => 'string', 'example' => 'a1b2c3d4...'],
                            'issued_at'  => ['type' => 'string', 'format' => 'date-time'],
                            'expires_at' => ['type' => 'string', 'format' => 'date-time'],
                        ],
                    ],
                    'ErrorResponse' => [
                        'type'       => 'object',
                        'properties' => [
                            'status'  => ['type' => 'string', 'example' => 'error'],
                            'message' => ['type' => 'string', 'example' => 'Unauthorized. Invalid API key.'],
                        ],
                    ],
                    'HealthResponse' => [
                        'type'       => 'object',
                        'properties' => [
                            'status'    => ['type' => 'string', 'example' => 'ok'],
                            'service'   => ['type' => 'string', 'example' => 'Hyu PACS & MCU Integration API'],
                            'version'   => ['type' => 'string', 'example' => 'v1'],
                            'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                            'database'  => [
                                'type'       => 'object',
                                'properties' => [
                                    'connected'   => ['type' => 'boolean', 'example' => true],
                                    'scans_count' => ['type' => 'integer', 'example' => 11],
                                ],
                            ],
                            'dicom_server' => [
                                'type'       => 'object',
                                'properties' => [
                                    'online'   => ['type' => 'boolean', 'example' => false],
                                    'port'     => ['type' => 'integer', 'example' => 4242],
                                    'ae_title' => ['type' => 'string', 'example' => 'HYU_PACS'],
                                ],
                            ],
                        ],
                    ],
                    'DicomTag' => [
                        'type'       => 'object',
                        'properties' => [
                            'group'       => ['type' => 'string', 'example' => '0010'],
                            'element'     => ['type' => 'string', 'example' => '0010'],
                            'vr'          => ['type' => 'string', 'example' => 'PN'],
                            'description' => ['type' => 'string', 'example' => "Patient's Name"],
                            'value'       => ['type' => 'string', 'example' => 'BUDI SANTOSO'],
                        ],
                    ],
                    'MedicalScan' => [
                        'type'       => 'object',
                        'properties' => [
                            'id'                 => ['type' => 'integer', 'example' => 1],
                            'patient_id'         => ['type' => 'string', 'nullable' => true, 'example' => 'CDC-00001'],
                            'accession_number'   => ['type' => 'string', 'nullable' => true, 'example' => 'ACC-20261208-001'],
                            'patient_name'       => ['type' => 'string', 'example' => 'Budi Santoso'],
                            'gender'             => ['type' => 'string', 'nullable' => true, 'enum' => ['L', 'P'], 'example' => 'L'],
                            'birth_date'         => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'example' => '1988-05-14'],
                            'age'                => ['type' => 'integer', 'nullable' => true, 'example' => 38],
                            'modality'           => ['type' => 'string', 'example' => 'Thorax PA'],
                            'study_description'  => ['type' => 'string', 'nullable' => true, 'example' => 'Thorax PA View'],
                            'mcu_status'         => ['type' => 'string', 'enum' => ['antrian_pendaftaran', 'siap_rontgen', 'rontgen_selesai', 'selesai_diagnosa'], 'example' => 'rontgen_selesai'],
                            'status_label'       => ['type' => 'string', 'example' => 'Citra Masuk (Siap Baca)'],
                            'station_name'       => ['type' => 'string', 'nullable' => true, 'example' => 'FUJIFILM_FDR_01'],
                            'doctor_name'        => ['type' => 'string', 'nullable' => true, 'example' => 'dr. Radiolog Sp.Rad'],
                            'diagnosis_notes'    => ['type' => 'string', 'nullable' => true, 'example' => 'Cor dan pulmo dalam batas normal.'],
                            'order_notes'        => ['type' => 'string', 'nullable' => true],
                            'study_instance_uid' => ['type' => 'string', 'nullable' => true],
                            'sop_instance_uid'   => ['type' => 'string', 'nullable' => true],
                            'has_image'          => ['type' => 'boolean', 'example' => true],
                            'preview_image_url'  => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                            'scan_image_url'     => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                            'denoised_image_url' => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                            'dicom_download_url' => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                            'dicom_tags_url'     => ['type' => 'string', 'format' => 'uri'],
                            'viewer_url'         => ['type' => 'string', 'format' => 'uri'],
                            'is_cine'            => ['type' => 'boolean', 'example' => false],
                            'frame_count'        => ['type' => 'integer', 'example' => 1],
                            'cine_fps'           => ['type' => 'number', 'format' => 'float', 'nullable' => true, 'example' => 19.0],
                            'cine_video_url'     => ['type' => 'string', 'format' => 'uri', 'nullable' => true],
                            'created_at'         => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                            'updated_at'         => ['type' => 'string', 'format' => 'date-time', 'nullable' => true],
                        ],
                    ],
                    'MedicalScanDetail' => [
                        'allOf' => [
                            ['$ref' => '#/components/schemas/MedicalScan'],
                            [
                                'type'       => 'object',
                                'properties' => [
                                    'cine_frames' => [
                                        'type'  => 'array',
                                        'items' => ['type' => 'string', 'format' => 'uri'],
                                    ],
                                    'dicom_tags' => [
                                        'type'  => 'array',
                                        'items' => ['$ref' => '#/components/schemas/DicomTag'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'CreateScanRequest' => [
                        'type'     => 'object',
                        'required' => ['patient_name', 'modality'],
                        'properties' => [
                            'patient_name'      => ['type' => 'string', 'example' => 'Ahmad Wijaya'],
                            'patient_id'        => ['type' => 'string', 'nullable' => true, 'example' => 'RM-2026-0091'],
                            'accession_number'  => ['type' => 'string', 'nullable' => true, 'example' => 'SIMRS-ACC-9001'],
                            'gender'            => ['type' => 'string', 'enum' => ['L', 'P'], 'example' => 'L'],
                            'birth_date'        => ['type' => 'string', 'format' => 'date', 'nullable' => true, 'example' => '1990-02-15'],
                            'age'               => ['type' => 'integer', 'nullable' => true, 'example' => 36],
                            'modality'          => ['type' => 'string', 'example' => 'Thorax PA'],
                            'study_description' => ['type' => 'string', 'nullable' => true, 'example' => 'MCU Tahunan - Thorax PA'],
                            'station_name'      => ['type' => 'string', 'nullable' => true, 'example' => 'FUJIFILM_FDR_01'],
                            'mcu_status'        => ['type' => 'string', 'enum' => ['antrian_pendaftaran', 'siap_rontgen', 'rontgen_selesai', 'selesai_diagnosa'], 'example' => 'siap_rontgen'],
                            'order_notes'       => ['type' => 'string', 'nullable' => true, 'example' => 'Pasien MCU paket eksekutif'],
                        ],
                    ],
                    'UpdateScanRequest' => [
                        'type'       => 'object',
                        'properties' => [
                            'patient_name'      => ['type' => 'string'],
                            'patient_id'        => ['type' => 'string', 'nullable' => true],
                            'accession_number'  => ['type' => 'string', 'nullable' => true],
                            'gender'            => ['type' => 'string', 'enum' => ['L', 'P']],
                            'birth_date'        => ['type' => 'string', 'format' => 'date', 'nullable' => true],
                            'age'               => ['type' => 'integer', 'nullable' => true],
                            'modality'          => ['type' => 'string'],
                            'study_description' => ['type' => 'string', 'nullable' => true],
                            'station_name'      => ['type' => 'string', 'nullable' => true],
                            'mcu_status'        => ['type' => 'string', 'enum' => ['antrian_pendaftaran', 'siap_rontgen', 'rontgen_selesai', 'selesai_diagnosa']],
                            'doctor_name'       => ['type' => 'string', 'nullable' => true],
                            'diagnosis_notes'   => ['type' => 'string', 'nullable' => true],
                            'order_notes'       => ['type' => 'string', 'nullable' => true],
                        ],
                    ],
                    'DiagnosisRequest' => [
                        'type'       => 'object',
                        'required'   => ['diagnosis_notes'],
                        'properties' => [
                            'diagnosis_notes' => ['type' => 'string', 'example' => 'Pulmo: tidak tampak infiltrat. Cor: CTR < 50%. Kesan: Thorax normal.'],
                            'doctor_name'     => ['type' => 'string', 'nullable' => true, 'example' => 'dr. Hendra, Sp.Rad'],
                        ],
                    ],
                    'SingleScanResponse' => [
                        'type'       => 'object',
                        'properties' => [
                            'status'  => ['type' => 'string', 'example' => 'success'],
                            'message' => ['type' => 'string'],
                            'data'    => ['$ref' => '#/components/schemas/MedicalScan'],
                        ],
                    ],
                    'SingleScanDetailResponse' => [
                        'type'       => 'object',
                        'properties' => [
                            'status' => ['type' => 'string', 'example' => 'success'],
                            'data'   => ['$ref' => '#/components/schemas/MedicalScanDetail'],
                        ],
                    ],
                    'PaginatedScansResponse' => [
                        'type'       => 'object',
                        'properties' => [
                            'status' => ['type' => 'string', 'example' => 'success'],
                            'data'   => [
                                'type'  => 'array',
                                'items' => ['$ref' => '#/components/schemas/MedicalScan'],
                            ],
                            'meta'   => [
                                'type'       => 'object',
                                'properties' => [
                                    'current_page' => ['type' => 'integer', 'example' => 1],
                                    'per_page'     => ['type' => 'integer', 'example' => 20],
                                    'total'        => ['type' => 'integer', 'example' => 11],
                                    'last_page'    => ['type' => 'integer', 'example' => 1],
                                    'from'         => ['type' => 'integer', 'nullable' => true, 'example' => 1],
                                    'to'           => ['type' => 'integer', 'nullable' => true, 'example' => 11],
                                ],
                            ],
                            'links'  => [
                                'type'       => 'object',
                                'properties' => [
                                    'first' => ['type' => 'string', 'nullable' => true],
                                    'last'  => ['type' => 'string', 'nullable' => true],
                                    'prev'  => ['type' => 'string', 'nullable' => true],
                                    'next'  => ['type' => 'string', 'nullable' => true],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        return response()->json($spec);
    }

    /**
     * @return array<string, mixed>
     */
    private function identifierParam(): array
    {
        return [
            'name'        => 'identifier',
            'in'          => 'path',
            'required'    => true,
            'description' => 'Hyu numeric ID (e.g. `1`) or `accession_number` (e.g. `ACC-20261208-001`)',
            'schema'      => ['type' => 'string'],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listQueryParameters(): array
    {
        return [
            ['name' => 'patient_id', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Exact Patient ID / MRN'],
            ['name' => 'accession_number', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Exact Accession Number'],
            ['name' => 'mcu_status', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['antrian_pendaftaran', 'siap_rontgen', 'rontgen_selesai', 'selesai_diagnosa']], 'description' => 'Filter by workflow status'],
            ['name' => 'modality', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Filter modality (partial match, e.g. Thorax, USG, CR, US)'],
            ['name' => 'station_name', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Filter acquisition station name'],
            ['name' => 'date_from', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date'], 'description' => 'Created date >= YYYY-MM-DD'],
            ['name' => 'date_to', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date'], 'description' => 'Created date <= YYYY-MM-DD'],
            ['name' => 'updated_since', 'in' => 'query', 'schema' => ['type' => 'string', 'format' => 'date-time'], 'description' => 'Incremental sync: records updated at or after ISO-8601 timestamp'],
            ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Search across patient_name, patient_id, accession_number, and study_description'],
            ['name' => 'sort_by', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['id', 'created_at', 'updated_at', 'patient_name'], 'default' => 'id']],
            ['name' => 'sort_dir', 'in' => 'query', 'schema' => ['type' => 'string', 'enum' => ['asc', 'desc'], 'default' => 'desc']],
            ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20]],
            ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateScanOperation(string $summary): array
    {
        return [
            'tags'        => ['Scans'],
            'summary'     => $summary,
            'parameters'  => [$this->identifierParam()],
            'requestBody' => [
                'required' => true,
                'content'  => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/UpdateScanRequest'],
                    ],
                ],
            ],
            'responses' => [
                '200' => [
                    'description' => 'Updated',
                    'content'     => [
                        'application/json' => [
                            'schema' => ['$ref' => '#/components/schemas/SingleScanResponse'],
                        ],
                    ],
                ],
                '401' => ['$ref' => '#/components/responses/Unauthorized'],
                '404' => ['$ref' => '#/components/responses/NotFound'],
                '422' => ['$ref' => '#/components/responses/ValidationError'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function diagnosisOperation(): array
    {
        return [
            'tags'        => ['Scans'],
            'summary'     => 'Submit or update radiology diagnosis',
            'description' => 'Saves radiologist expertise notes and automatically transitions `mcu_status` to `selesai_diagnosa`.',
            'parameters'  => [$this->identifierParam()],
            'requestBody' => [
                'required' => true,
                'content'  => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/DiagnosisRequest'],
                    ],
                ],
            ],
            'responses' => [
                '200' => [
                    'description' => 'Diagnosis saved',
                    'content'     => [
                        'application/json' => [
                            'schema' => ['$ref' => '#/components/schemas/SingleScanResponse'],
                        ],
                    ],
                ],
                '401' => ['$ref' => '#/components/responses/Unauthorized'],
                '404' => ['$ref' => '#/components/responses/NotFound'],
                '422' => ['$ref' => '#/components/responses/ValidationError'],
            ],
        ];
    }
}

