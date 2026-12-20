<?php

namespace App\Events;

use App\Models\LiveScreenShareRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LiveScreenShareResolvedEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public LiveScreenShareRequest $request,
        public bool $canPublishScreen,
        public bool $livekitUpdated = true,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('live.'.$this->request->live_session_id),
            new PrivateChannel('live.'.$this->request->live_session_id.'.admin'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'screen_share.resolved';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'session_id' => $this->request->live_session_id,
            'request_id' => $this->request->id,
            'participant_id' => $this->request->participant_id,
            'status' => $this->request->status,
            'can_publish_screen' => $this->canPublishScreen,
            'livekit_updated' => $this->livekitUpdated,
        ];
    }
}
