<?php

namespace App\Http\Controllers;

use App\Enums\SessionStatus;
use App\Events\LiveParticipantPermissionsUpdatedEvent;
use App\Events\LiveScreenShareRequestEvent;
use App\Events\LiveScreenShareResolvedEvent;
use App\Models\LiveParticipant;
use App\Models\LiveScreenShareRequest;
use App\Models\LiveSession;
use App\Services\LiveKitService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Livekit\TrackSource;

class LiveScreenShareController extends Controller
{
    public function __construct(protected LiveKitService $liveKit) {}

    public function requestShare(Request $request, LiveSession $session)
    {
        if ((string) $session->status !== SessionStatus::Live->value) {
            abort(400, 'Session is not live.');
        }

        $participant = LiveParticipant::where('live_session_id', $session->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if ($request->user()->role === 'admin' || $session->screen_share_mode === 'open') {
            $participant->update(['can_publish_screen' => true]);
            $this->syncLiveKitPermissions($session, $participant);

            return response()->json([
                'message' => 'Screen share permitted.',
                'data' => [
                    'status' => 'approved',
                    'can_publish_screen' => true,
                ],
            ]);
        }

        if ($participant->can_publish_screen) {
            return response()->json([
                'message' => 'Screen share already permitted.',
                'data' => [
                    'status' => 'approved',
                    'can_publish_screen' => true,
                ],
            ]);
        }

        $shareRequest = LiveScreenShareRequest::where('live_session_id', $session->id)
            ->where('participant_id', $participant->id)
            ->where('status', 'pending')
            ->first();

        if (! $shareRequest) {
            $shareRequest = LiveScreenShareRequest::create([
                'live_session_id' => $session->id,
                'participant_id' => $participant->id,
                'status' => 'pending',
                'requested_at' => now(),
            ]);

            broadcast(new LiveScreenShareRequestEvent($shareRequest));
        }

        return response()->json([
            'message' => 'Screen share request sent.',
            'data' => [
                'id' => $shareRequest->id,
                'status' => $shareRequest->status,
                'can_publish_screen' => false,
            ],
        ]);
    }

    public function queue(Request $request, LiveSession $session)
    {
        Gate::authorize('adminManage', $session);

        $requests = LiveScreenShareRequest::with('participant.user:id,name')
            ->where('live_session_id', $session->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $requests]);
    }

    public function approve(Request $request, LiveScreenShareRequest $shareRequest)
    {
        $session = $shareRequest->session;
        Gate::authorize('adminManage', $session);

        $shareRequest->update([
            'status' => 'approved',
            'resolved_at' => now(),
            'resolved_by' => $request->user()->id,
        ]);

        $participant = $shareRequest->participant;
        $participant->update(['can_publish_screen' => true]);
        $updated = $this->syncLiveKitPermissions($session, $participant);

        broadcast(new LiveScreenShareResolvedEvent($shareRequest, true, $updated));
        broadcast(new LiveParticipantPermissionsUpdatedEvent($session, $participant->fresh(), $updated));

        self::auditLog('approved', $session, $participant, $request->user()->id);

        return response()->json(['message' => 'Screen share approved', 'data' => $shareRequest->fresh()]);
    }

    public function deny(Request $request, LiveScreenShareRequest $shareRequest)
    {
        $session = $shareRequest->session;
        Gate::authorize('adminManage', $session);

        $shareRequest->update([
            'status' => 'denied',
            'resolved_at' => now(),
            'resolved_by' => $request->user()->id,
        ]);

        broadcast(new LiveScreenShareResolvedEvent($shareRequest, false, true));
        self::auditLog('denied', $session, $shareRequest->participant, $request->user()->id);

        return response()->json(['message' => 'Screen share denied', 'data' => $shareRequest->fresh()]);
    }

    public function forceStop(Request $request, LiveSession $session, LiveParticipant $participant)
    {
        Gate::authorize('adminManage', $session);
        if ($participant->live_session_id !== $session->id) {
            abort(404);
        }

        LiveScreenShareRequest::where('live_session_id', $session->id)
            ->where('participant_id', $participant->id)
            ->whereIn('status', ['pending', 'approved'])
            ->update([
                'status' => 'revoked',
                'resolved_at' => now(),
                'resolved_by' => $request->user()->id,
            ]);

        if ($participant->role !== 'admin') {
            $participant->update(['can_publish_screen' => false]);
        }

        $this->liveKit->mutePublishedTrackBySource(
            $session->livekit_room_name,
            $participant->livekit_identity,
            TrackSource::SCREEN_SHARE,
            true,
        );
        $this->liveKit->mutePublishedTrackBySource(
            $session->livekit_room_name,
            $participant->livekit_identity,
            TrackSource::SCREEN_SHARE_AUDIO,
            true,
        );

        $updated = $this->syncLiveKitPermissions($session, $participant);

        $latest = LiveScreenShareRequest::where('live_session_id', $session->id)
            ->where('participant_id', $participant->id)
            ->latest('id')
            ->first();

        if ($latest) {
            broadcast(new LiveScreenShareResolvedEvent($latest, (bool) $participant->can_publish_screen, $updated));
        }
        broadcast(new LiveParticipantPermissionsUpdatedEvent($session, $participant->fresh(), $updated));

        self::auditLog('force_stopped', $session, $participant, $request->user()->id);

        return response()->json([
            'message' => 'Screen share stopped.',
            'data' => $participant->fresh(),
        ]);
    }

    /**
     * Audit lifecycle events (started|stopped|cancelled|os_stopped) without storing content.
     */
    public function audit(Request $request, LiveSession $session)
    {
        $validated = $request->validate([
            'action' => 'required|in:started,stopped,cancelled,os_stopped',
        ]);

        $participant = LiveParticipant::where('live_session_id', $session->id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        $action = $validated['action'];

        // In ask_first mode, revoke patient's screen-share grant as soon as sharing stops.
        if (
            in_array($action, ['stopped', 'os_stopped'], true)
            && $participant->role !== 'admin'
            && $session->screen_share_mode === 'ask_first'
            && $participant->can_publish_screen
        ) {
            $participant->update(['can_publish_screen' => false]);
            LiveScreenShareRequest::where('live_session_id', $session->id)
                ->where('participant_id', $participant->id)
                ->where('status', 'approved')
                ->update(['status' => 'revoked', 'resolved_at' => now()]);
            $updated = $this->syncLiveKitPermissions($session, $participant);
            broadcast(new LiveParticipantPermissionsUpdatedEvent($session, $participant->fresh(), $updated));
        }

        self::auditLog($action, $session, $participant, $request->user()->id);

        return response()->json(['status' => 'ok']);
    }

    protected function syncLiveKitPermissions(LiveSession $session, LiveParticipant $participant): bool
    {
        $res = $this->liveKit->updateParticipantPermissions(
            $session->livekit_room_name,
            $participant->livekit_identity,
            (bool) $participant->can_publish_audio,
            (bool) ($participant->can_publish_video ?? true),
            (bool) ($participant->can_publish_screen ?? false),
        );

        return $res !== null;
    }

    public static function auditLog(
        string $action,
        LiveSession $session,
        ?LiveParticipant $participant,
        ?int $actorUserId,
    ): void {
        $payload = [
            'action' => $action,
            'session_id' => $session->id,
            'participant_id' => $participant?->id,
            'identity' => $participant?->livekit_identity,
            'actor_user_id' => $actorUserId,
        ];

        Log::info('[Live][ScreenShare][Audit] '.$action, $payload);

        @file_put_contents(
            storage_path('logs/api_trace.log'),
            date('Y-m-d H:i:s')
                .' | AUDIT screen_share.'.$action
                .' | USER='.($actorUserId ?? '-')
                .' | STATUS=200'
                .' | BODY='.json_encode($payload)."\n",
            FILE_APPEND | LOCK_EX
        );
    }
}
