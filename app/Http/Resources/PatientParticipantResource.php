<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PatientParticipantResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            "id" => $this->id,
            "role" => $this->role,
            "anonymous_label" => $this->anonymous_label,
            "livekit_identity" => $this->livekit_identity,
            "status" => $this->status,
            "can_publish_audio" => (bool) $this->can_publish_audio,
            "can_publish_video" => (bool) ($this->can_publish_video ?? true),
            "can_publish_screen" => (bool) ($this->can_publish_screen ?? false),
        ];
    }
}
