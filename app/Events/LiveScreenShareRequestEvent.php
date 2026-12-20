<?php

namespace App\Events;

use App\Models\LiveScreenShareRequest;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class LiveScreenShareRequestEvent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public LiveScreenShareRequest $request;

    public function __construct(LiveScreenShareRequest $request)
    {
        $this->request = $request->load('participant.user');
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('live.'.$this->request->live_session_id.'.admin')];
    }

    public function broadcastAs(): string
    {
        return 'screen_share.requested';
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
            'participant_name' => $this->request->participant?->user?->name
                ?? $this->request->participant?->anonymous_label,
            'status' => $this->request->status,
        ];
    }
}
