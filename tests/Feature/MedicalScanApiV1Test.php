<?php

namespace Tests\Feature;

use App\Models\MedicalScan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MedicalScanApiV1Test extends TestCase
{
    use RefreshDatabase;

    private string $apiKey = 'test-hyu-api-key-12345';
    private string $jwtSecret = 'test-jwt-secret-key-for-hs256-signing-0123456789';

    public function createApplication()
    {
        $app = parent::createApplication();
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('hyu_api.keys', [$this->apiKey, 'secondary-key-67890']);
        config()->set('hyu_api.jwt_secret', $this->jwtSecret);
        config()->set('hyu_api.jwt_ttl_minutes', 60);
        config()->set('hyu_api.rate_limit_per_minute', 120);
    }

    private function obtainJwt(?string $apiKey = null, ?string $clientId = 'simrs-test'): string
    {
        $key     = $apiKey ?? $this->apiKey;
        $payload = $clientId ? ['client_id' => $clientId] : [];

        $res = $this->withHeaders(['X-API-Key' => $key])
            ->postJson('/api/v1/auth/token', $payload);

        $res->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('token_type', 'Bearer');

        return (string) $res->json('access_token');
    }

    private function encodeJwt(array $header, array $payload, string $secret): string
    {
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        $h = $b64(json_encode($header, JSON_THROW_ON_ERROR));
        $p = $b64(json_encode($payload, JSON_THROW_ON_ERROR));
        $s = $b64(hash_hmac('sha256', "{$h}.{$p}", $secret, true));

        return "{$h}.{$p}.{$s}";
    }

    public function test_auth_token_endpoint_validates_api_key_and_issues_jwt(): void
    {
        // Missing / wrong key rejected
        $this->postJson('/api/v1/auth/token')->assertStatus(401);
        $this->withHeaders(['X-API-Key' => 'wrong-key'])
            ->postJson('/api/v1/auth/token')
            ->assertStatus(401);

        // Disabled when HYU_API_KEYS empty
        config()->set('hyu_api.keys', []);
        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->postJson('/api/v1/auth/token')
            ->assertStatus(503);

        // Restore keys and issue via body.api_key
        config()->set('hyu_api.keys', [$this->apiKey]);
        $res = $this->postJson('/api/v1/auth/token', [
            'api_key'   => $this->apiKey,
            'client_id' => 'his-client',
        ]);

        $res->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('expires_in', 3600)
            ->assertJsonPath('subject', 'his-client')
            ->assertJsonStructure(['access_token', 'expires_at']);
    }

    public function test_protected_routes_reject_missing_raw_key_tampered_or_expired_jwt(): void
    {
        // Missing token
        $this->getJson('/api/v1/scans')->assertStatus(401);

        // Sending raw X-API-Key directly instead of exchanging for JWT is rejected
        $this->withHeaders(['X-API-Key' => $this->apiKey])
            ->getJson('/api/v1/scans')
            ->assertStatus(401)
            ->assertJsonFragment(['status' => 'error']);

        // Malformed token
        $this->withToken('not-a-jwt')->getJson('/api/v1/scans')->assertStatus(401);

        // Tampered signature
        $validJwt = $this->obtainJwt();
        $parts    = explode('.', $validJwt);
        $tampered = $parts[0] . '.' . $parts[1] . '.tampered_sig';
        $this->withToken($tampered)->getJson('/api/v1/scans')->assertStatus(401);

        // Algorithm confusion (alg: none)
        $noneAlg = $this->encodeJwt(
            ['alg' => 'none', 'typ' => 'JWT'],
            ['sub' => 'attacker', 'exp' => time() + 600],
            $this->jwtSecret
        );
        $this->withToken($noneAlg)->getJson('/api/v1/scans')->assertStatus(401);

        // Expired token
        $expiredJwt = $this->encodeJwt(
            ['alg' => 'HS256', 'typ' => 'JWT'],
            ['sub' => 'simrs', 'iat' => time() - 7200, 'nbf' => time() - 7200, 'exp' => time() - 10],
            $this->jwtSecret
        );
        $this->withToken($expiredJwt)
            ->getJson('/api/v1/scans')
            ->assertStatus(401)
            ->assertJsonPath('message', 'JWT token has expired.');
    }

    public function test_jwt_me_and_refresh_and_health_endpoints(): void
    {
        $jwt = $this->obtainJwt('secondary-key-67890', 'ris-portal');

        $me = $this->withToken($jwt)->getJson('/api/v1/auth/me');
        $me->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('subject', 'ris-portal')
            ->assertJsonStructure(['token_id', 'issued_at', 'expires_at']);

        $firstTokenId = $me->json('token_id');

        $refreshed = $this->withToken($jwt)->postJson('/api/v1/auth/refresh');
        $refreshed->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('subject', 'ris-portal');

        $newJwt = (string) $refreshed->json('access_token');
        $me2    = $this->withToken($newJwt)->getJson('/api/v1/auth/me');
        $me2->assertOk();
        $this->assertNotSame($firstTokenId, $me2->json('token_id'));

        $this->withToken($newJwt)
            ->getJson('/api/v1/health')
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('database.connected', true);
    }

    public function test_full_crud_flow_with_dual_identifiers_and_diagnosis(): void
    {
        $jwt = $this->obtainJwt();

        // 1. Create order with custom accession number
        $createRes = $this->withToken($jwt)
            ->postJson('/api/v1/scans', [
                'patient_name'      => 'Ahmad Wijaya',
                'patient_id'        => 'RM-2026-0091',
                'accession_number'  => 'SIMRS-ACC-9001',
                'gender'            => 'L',
                'birth_date'        => '1990-02-15',
                'age'               => 36,
                'modality'          => 'Thorax PA',
                'study_description' => 'MCU Tahunan - Thorax PA',
                'order_notes'       => 'Integrasi dari SIMRS',
            ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.accession_number', 'SIMRS-ACC-9001')
            ->assertJsonPath('data.mcu_status', 'siap_rontgen')
            ->assertJsonPath('data.has_image', false);

        $scanId = $createRes->json('data.id');

        // 2. Duplicate accession_number returns 422
        $this->withToken($jwt)
            ->postJson('/api/v1/scans', [
                'patient_name'     => 'Duplicate Test',
                'accession_number' => 'SIMRS-ACC-9001',
                'modality'         => 'Thorax PA',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['accession_number']);

        // 3. Auto-generated accession_number & patient_id when omitted
        $autoRes = $this->withToken($jwt)
            ->postJson('/api/v1/scans', [
                'patient_name' => 'Siti Aminah',
                'modality'     => 'USG Abdomen',
            ]);
        $autoRes->assertStatus(201);
        $this->assertNotEmpty($autoRes->json('data.patient_id'));
        $this->assertNotEmpty($autoRes->json('data.accession_number'));

        // 4. Fetch by numeric ID and by accession_number
        $this->withToken($jwt)
            ->getJson("/api/v1/scans/{$scanId}")
            ->assertOk()
            ->assertJsonPath('data.patient_name', 'Ahmad Wijaya')
            ->assertJsonStructure(['data' => ['dicom_tags', 'cine_frames']]);

        $this->withToken($jwt)
            ->getJson('/api/v1/scans/SIMRS-ACC-9001')
            ->assertOk()
            ->assertJsonPath('data.id', $scanId);

        // 5. Partial update via PATCH
        $this->withToken($jwt)
            ->patchJson('/api/v1/scans/SIMRS-ACC-9001', [
                'station_name' => 'FUJIFILM_FDR_01',
                'order_notes'  => 'Updated via SIMRS',
            ])
            ->assertOk()
            ->assertJsonPath('data.station_name', 'FUJIFILM_FDR_01')
            ->assertJsonPath('data.order_notes', 'Updated via SIMRS');

        // 6. Submit radiologist diagnosis
        $this->withToken($jwt)
            ->putJson("/api/v1/scans/{$scanId}/diagnosis", [
                'diagnosis_notes' => '<b>Cor</b> dan pulmo dalam batas normal.',
                'doctor_name'     => 'dr. Hendra, Sp.Rad',
            ])
            ->assertOk()
            ->assertJsonPath('data.mcu_status', 'selesai_diagnosa')
            ->assertJsonPath('data.doctor_name', 'dr. Hendra, Sp.Rad')
            ->assertJsonPath('data.diagnosis_notes', 'Cor dan pulmo dalam batas normal.');

        // 7. Delete scan and confirm 404 afterwards
        $this->withToken($jwt)
            ->deleteJson('/api/v1/scans/SIMRS-ACC-9001')
            ->assertOk()
            ->assertJsonPath('deleted.id', $scanId);

        $this->withToken($jwt)
            ->getJson("/api/v1/scans/{$scanId}")
            ->assertStatus(404);
    }

    public function test_list_pagination_filters_and_worklist(): void
    {
        $jwt = $this->obtainJwt();

        $old = MedicalScan::create([
            'patient_id'       => 'RM-001',
            'accession_number' => 'ACC-OLD-001',
            'patient_name'     => 'Pasien Lama',
            'modality'         => 'Thorax PA',
            'mcu_status'       => 'siap_rontgen',
        ]);
        MedicalScan::where('id', $old->id)->update([
            'created_at' => Carbon::now()->subDays(5),
            'updated_at' => Carbon::now()->subDays(5),
        ]);

        MedicalScan::create([
            'patient_id'         => 'RM-002',
            'accession_number'   => 'ACC-NEW-002',
            'patient_name'       => 'Pasien Baru USG',
            'modality'           => 'USG Abdomen',
            'mcu_status'         => 'rontgen_selesai',
            'preview_image_path' => 'scan-assets/usg_sample.jpg',
        ]);

        // Worklist defaults to siap_rontgen
        $this->withToken($jwt)
            ->getJson('/api/v1/worklist')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.accession_number', 'ACC-OLD-001');

        // Filter by updated_since
        $since = urlencode(Carbon::now()->subDay()->toIso8601String());
        $this->withToken($jwt)
            ->getJson("/api/v1/scans?updated_since={$since}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.accession_number', 'ACC-NEW-002');

        // Search q + modality filter
        $this->withToken($jwt)
            ->getJson('/api/v1/scans?q=Baru&modality=USG')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.patient_id', 'RM-002');
    }

    public function test_dicom_tags_and_protected_dicom_download(): void
    {
        $jwt = $this->obtainJwt();

        $waiting = MedicalScan::create([
            'patient_id'       => 'RM-WAIT',
            'accession_number' => 'ACC-WAIT-1',
            'patient_name'     => 'Belum Foto',
            'modality'         => 'Thorax PA',
            'mcu_status'       => 'siap_rontgen',
        ]);

        $this->withToken($jwt)
            ->getJson("/api/v1/scans/{$waiting->id}/dicom-file")
            ->assertStatus(404);

        $this->withToken($jwt)
            ->getJson('/api/v1/scans/ACC-WAIT-1/tags')
            ->assertOk()
            ->assertJsonPath('accession_number', 'ACC-WAIT-1');

        $done = MedicalScan::create([
            'patient_id'         => 'RM-DONE',
            'accession_number'   => 'ACC-DONE-1',
            'patient_name'       => 'Sudah Foto',
            'modality'           => 'Thorax PA',
            'mcu_status'         => 'rontgen_selesai',
            'preview_image_path' => 'scan-assets/raw_toraks.jpg',
            'dicom_raw_path'     => 'sample_toraks.dcm',
        ]);

        if (file_exists(base_path('sample_toraks.dcm'))) {
            $dl = $this->withToken($jwt)
                ->get("/api/v1/scans/{$done->id}/dicom-file");
            $dl->assertOk();
            $this->assertStringContainsString('application/dicom', (string) $dl->headers->get('content-type'));
        }
    }

    public function test_swagger_docs_and_openapi_spec_include_jwt_auth(): void
    {
        $this->getJson('/api/openapi.json')
            ->assertOk()
            ->assertJsonPath('openapi', '3.0.3')
            ->assertJsonPath('components.securitySchemes.BearerAuth.bearerFormat', 'JWT')
            ->assertJsonPath('paths./api/v1/auth/token.post.summary', 'Authenticate and obtain a Bearer JWT');

        $this->get('/api/docs')
            ->assertOk()
            ->assertSee('swagger-ui-bundle.js', false);
    }

    public function test_existing_internal_web_api_endpoints_remain_accessible(): void
    {
        $this->getJson('/api/worklist')
            ->assertOk()
            ->assertJsonPath('status', 'success');
    }
}
