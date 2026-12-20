<?php

namespace App\Http\Controllers;

use App\Enums\SessionStatus;
use App\Models\LiveParticipant;
use App\Models\LiveSession;
use App\Services\Calendar\SessionScheduleService;
use App\Services\LiveKitWebhookVerifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * استقبال webhooks الخاصة بـ LiveKit (دخول/مغادرة المشاركين، انتهاء الغرفة).
 *
 * الأمان: كل طلب لازم يكون موقّع بـ JWT من LiveKit (هيدر Authorization)
 * ومتحقّق منه عبر [LiveKitWebhookVerifier] — وإلا أي حد يقدر يبعت
 * طلب مزيف ينهي جلسة أو يغيّر حالة مشارك.
 *
 * كتابة حالة الجلسة لا تتم هنا مباشرة: تمر عبر SessionScheduleService حتى لا يُنقض
 * قانون الحالة الواحد في موضعين.
 */
class LiveKitWebhookController extends Controller
{
    public function __construct(
        protected LiveKitWebhookVerifier $verifier,
        private readonly SessionScheduleService $sessions,
    ) {}

    public function handle(Request $request)
    {
        $rawBody = (string) $request->getContent();

        [$ok, $reason, $claims] = $this->verifier->verify(
            $rawBody,
            $request->header('Authorization'),
        );

        if (! $ok) {
            Log::warning('LiveKit webhook rejected.', [
                'reason' => $reason,
                'ip' => $request->ip(),
                'room' => $claims['sub'] ?? null,
            ]);

            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $event = json_decode($rawBody, true);
        if (! is_array($event)) {
            return response()->json(['status' => 'ok']);
        }

        $eventName = $event['event'] ?? null;
        $roomName = $event['room']['name'] ?? ($claims['sub'] ?? null);
        $identity = $event['participant']['identity'] ?? null;

        if (! $eventName || ! $roomName) {
            return response()->json(['status' => 'ok']);
        }

        $session = LiveSession::where('livekit_room_name', $roomName)->first();
        if (! $session) {
            Log::info('LiveKit webhook for unknown room.', ['room' => $roomName, 'event' => $eventName]);

            return response()->json(['status' => 'ok']);
        }

        $participant = $identity
            ? LiveParticipant::where('live_session_id', $session->id)
                ->where('livekit_identity', $identity)
                ->first()
            : null;

        if ($eventName === 'participant_joined' && $participant) {
            $participant->update(['status' => 'connected', 'left_at' => null, 'joined_at' => $participant->joined_at ?? now()]);
        } elseif ($eventName === 'participant_left' && $participant) {
            $participant->update(['status' => 'left', 'left_at' => now()]);
        } elseif ($eventName === 'room_finished') {
            // انتهاء الغرفة = انتهاء الجلسة، ما دامت في حالة «الغرفة تعمل أو مُفترضة».
            // ملغاة أو فائتة أو منتهية لا تُمسّ: بوّابة خارجية لا تردّ جلسة أغلقها الأدمن.
            if (in_array((string) $session->status, SessionStatus::CLOSABLE, true)) {
                $this->sessions->markEnded($session);
            }
            LiveParticipant::where('live_session_id', $session->id)
                ->where('status', 'connected')
                ->update(['status' => 'left', 'left_at' => now()]);
        } elseif ($eventName === 'track_published' || $eventName === 'track_unpublished') {
            $source = $event['track']['source'] ?? null;
            if (in_array((string) $source, ['SCREEN_SHARE', 'screen_share', '3'], true)) {
                LiveScreenShareController::auditLog(
                    'webhook_'.$eventName,
                    $session,
                    $participant,
                    $participant?->user_id
                );
            }
            Log::info('LiveKit track event.', [
                'room' => $roomName,
                'event' => $eventName,
                'track' => $event['track']['info']['name'] ?? null,
                'source' => $source,
            ]);
        }

        Log::info('LiveKit webhook handled.', [
            'room' => $roomName,
            'event' => $eventName,
            'identity' => $identity,
        ]);

        return response()->json(['status' => 'ok']);
    }
}
