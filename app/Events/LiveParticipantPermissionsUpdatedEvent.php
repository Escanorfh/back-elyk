<?php

namespace App\Events;

use App\Models\LiveParticipant;
use App\Models\LiveSession;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LiveParticipantPermissionsUpdatedEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public LiveSession $session,
        public LiveParticipant $participant,
        public bool $livekitUpdated = true,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('live.'.$this->session->id),
            new PrivateChannel('live.'.$this->session->id.'.admin'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'participant.permission';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'session_id' => $this->session->id,
            'participant_id' => $this->participant->id,
            'can_publish_audio' => (bool) $this->participant->can_publish_audio,
            'can_publish_video' => (bool) $this->participant->can_publish_video,
            'can_publish_screen' => (bool) $this->participant->can_publish_screen,
            'patients_can_share_camera' => (bool) $this->session->patients_can_share_camera,
            'screen_share_mode' => $this->session->screen_share_mode ?? 'ask_first',
            'livekit_updated' => $this->livekitUpdated,
        ];
    }
}
