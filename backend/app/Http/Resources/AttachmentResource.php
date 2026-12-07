<?php

namespace App\Http\Resources;

use App\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Attachment */
class AttachmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'question_key' => $this->question_key,
            'name' => $this->original_name,
            'mime_type' => $this->mime_type,
            'size' => $this->size,
            'analysis_status' => $this->analysis_status,
            // Chờ đọc quá 20 phút (job bị dừng giữa chừng): giao diện cho phép bấm đọc lại
            'analysis_stalled' => $this->analysis_status === 'pending' && $this->updated_at?->lt(now()->subMinutes(20)),
            'download_url' => url("/api/v1/attachments/{$this->id}/download"),
        ];
    }
}
