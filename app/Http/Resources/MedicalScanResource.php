<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MedicalScanResource extends JsonResource
{
    /** @var array<string, mixed>|null */
    private ?array $extraDetail;

    public function __construct($resource, ?array $extraDetail = null)
    {
        parent::__construct($resource);
        $this->extraDetail = $extraDetail;
    }

    /**
     * Transform the MedicalScan model into a standardized external API payload.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $hasExamined = ($this->mcu_status !== 'siap_rontgen')
            && (!empty($this->preview_image_path) || !empty($this->scan_image_path));

        $data = [
            'id'                 => $this->id,
            'patient_id'         => $this->patient_id,
            'accession_number'   => $this->accession_number,
            'patient_name'       => $this->patient_name,
            'gender'             => $this->gender,
            'birth_date'         => $this->birth_date ? $this->birth_date->format('Y-m-d') : null,
            'age'                => $this->age,
            'modality'           => $this->modality,
            'study_description'  => $this->study_description,
            'mcu_status'         => $this->mcu_status,
            'status_label'       => $this->status_label,
            'station_name'       => $this->station_name,
            'doctor_name'        => $this->doctor_name,
            'diagnosis_notes'    => $this->diagnosis_notes,
            'order_notes'        => $this->order_notes,
            'study_instance_uid' => $this->study_instance_uid,
            'sop_instance_uid'   => $this->sop_instance_uid,
            'has_image'          => $hasExamined,
            'preview_image_url'  => $hasExamined && $this->preview_image_path ? $this->resolvePublicUrl($this->preview_image_path) : null,
            'scan_image_url'     => $hasExamined && $this->scan_image_path ? $this->resolvePublicUrl($this->scan_image_path) : null,
            'denoised_image_url' => $hasExamined && $this->denoised_image_path ? $this->resolvePublicUrl($this->denoised_image_path) : null,
            'dicom_download_url' => $hasExamined && $this->dicom_raw_path
                ? route('api.v1.scans.dicom-file', ['identifier' => $this->id])
                : null,
            'dicom_tags_url'     => route('api.v1.scans.tags', ['identifier' => $this->id]),
            'viewer_url'         => route('scans.show', ['id' => $this->id]),
            'is_cine'            => (bool) $this->is_cine,
            'frame_count'        => (int) ($this->frame_count ?? 1),
            'cine_fps'           => $this->cine_fps !== null ? (float) $this->cine_fps : null,
            'cine_video_url'     => $this->is_cine && $this->cine_video_path ? $this->resolvePublicUrl($this->cine_video_path) : null,
            'created_at'         => $this->created_at?->toIso8601String(),
            'updated_at'         => $this->updated_at?->toIso8601String(),
        ];

        if ($this->extraDetail !== null) {
            $data = array_merge($data, $this->extraDetail);
        }

        return $data;
    }

    private function resolvePublicUrl(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return asset(ltrim($path, '/'));
    }
}

