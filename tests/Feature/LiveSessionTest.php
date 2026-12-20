<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use App\Models\User;
use App\Models\LiveSession;

class LiveSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_and_start_live_session()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        
        $response = $this->actingAs($admin)->postJson('/api/v1/live-sessions', [
            'title' => 'Test Session'
        ]);
        
        $response->assertStatus(200);
        $this->assertEquals('scheduled', $response->json('data.status'));
        $sessionId = $response->json('data.id');

        // Mock LiveKitService to not actually hit LiveKit API
        $this->mock(\App\Services\LiveKitService::class, function ($mock) {
            $mock->shouldReceive('createRoom')->once();
        });

        $startResponse = $this->actingAs($admin)->postJson("/api/v1/live-sessions/{$sessionId}/start");
        $startResponse->assertStatus(200);
        $this->assertEquals('live', $startResponse->json('data.status'));
    }

    public function test_patient_can_join_live_session()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);
        
        $session = LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Test',
            'status' => 'live',
            'livekit_room_name' => 'room_test'
        ]);

        // Dual-gate: free session still needs an approved invite when the
        // session requires admin approval (default true).
        \App\Models\LiveSessionPatient::create([
            'live_session_id' => $session->id,
            'patient_id' => $patient->id,
            'approval_status' => 'approved',
            'approved_at' => now(),
        ]);

        $this->mock(\App\Services\LiveKitService::class, function ($mock) {
            $mock->shouldReceive('createAccessToken')->once()->andReturn('fake_token_jwt');
        });

        $response = $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/join-token");
        
        $response->assertStatus(200);
        $this->assertEquals('fake_token_jwt', $response->json('data.token'));
        $this->assertFalse($response->json('data.participant.can_publish_audio'));
        $this->assertArrayNotHasKey('user', $response->json('data.participant')); // Anonymous for patient
    }

    public function test_patient_can_raise_hand_and_admin_can_approve()
    {
        \Illuminate\Support\Facades\Event::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);
        
        $session = LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Test',
            'status' => 'live',
            'livekit_room_name' => 'room_test'
        ]);

        $participant = \App\Models\LiveParticipant::create([
            'live_session_id' => $session->id,
            'user_id' => $patient->id,
            'role' => 'patient',
            'anonymous_label' => 'Participant 1',
            'livekit_identity' => 'participant_123',
            'status' => 'connected',
            'joined_at' => now(),
        ]);

        // Patient raises hand
        $raiseResponse = $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/raise-hand");
        $raiseResponse->assertStatus(200);
        $this->assertEquals('raised_hand', $participant->fresh()->status);
        
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\LiveRaiseHandEvent::class);

        $handRequest = \App\Models\LiveRaiseHandRequest::where('participant_id', $participant->id)->first();
        
        // Mock LiveKitService for approval
        $this->mock(\App\Services\LiveKitService::class, function ($mock) {
            $mock->shouldReceive('updateParticipantPermissions')->once();
        });

        // Admin approves
        $approveResponse = $this->actingAs($admin)->postJson("/api/v1/raise-hand-requests/{$handRequest->id}/approve");
        $approveResponse->assertStatus(200);
        
        $this->assertEquals('speaking', $participant->fresh()->status);
        $this->assertTrue($participant->fresh()->can_publish_audio);
    }

    public function test_patient_can_send_private_chat_to_admin()
    {
        \Illuminate\Support\Facades\Event::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);
        
        $session = LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Test',
            'status' => 'live',
            'livekit_room_name' => 'room_test'
        ]);

        $participant = \App\Models\LiveParticipant::create([
            'live_session_id' => $session->id,
            'user_id' => $patient->id,
            'role' => 'patient',
            'anonymous_label' => 'Participant 1',
            'livekit_identity' => 'participant_123',
            'status' => 'connected',
            'joined_at' => now(),
        ]);

        $chatResponse = $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/chat", [
            'body' => 'Hello admin'
        ]);
        
        $chatResponse->assertStatus(200);
        
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\LiveChatMessageEvent::class);

        // Verify outsider patient cannot list chats, while joined participant and admin can
        $outsider = User::factory()->create(['role' => 'patient']);
        $this->actingAs($outsider)->getJson("/api/v1/live-sessions/{$session->id}/chat")->assertStatus(403);
        $this->actingAs($patient)->getJson("/api/v1/live-sessions/{$session->id}/chat")->assertStatus(200);
        
        // Verify admin can list chats
        $this->actingAs($admin)->getJson("/api/v1/live-sessions/{$session->id}/chat")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_join_token_enforces_dual_gate_and_passes_camera_screen_permissions()
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);

        $session = LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Paid Session',
            'status' => 'live',
            'fee_amount' => 150,
            'fee_currency' => 'EGP',
            'requires_admin_approval' => true,
            'patients_can_share_camera' => true,
            'screen_share_mode' => 'ask_first',
            'livekit_room_name' => 'room_dual_gate',
        ]);

        $this->mock(\App\Services\LiveKitService::class, function ($mock) {
            $mock->shouldReceive('createAccessToken')
                ->once()
                ->withArgs(function ($room, $id, $name, $audio, $video, $screen) {
                    return $room === 'room_dual_gate'
                        && $audio === false
                        && $video === true
                        && $screen === false;
                })
                ->andReturn('jwt_patient');
        });

        // Gate 1: unpaid -> 402
        $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/join-token")
            ->assertStatus(402);

        \App\Models\LiveSessionPayment::create([
            'live_session_id' => $session->id,
            'patient_id' => $patient->id,
            'amount' => 150,
            'currency' => 'EGP',
            'status' => 'paid',
            'paid_at' => now(),
        ]);

        // Gate 2: pending approval -> 403
        \App\Models\LiveSessionPatient::create([
            'live_session_id' => $session->id,
            'patient_id' => $patient->id,
            'approval_status' => 'pending_approval',
        ]);
        $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/join-token")
            ->assertStatus(403);

        // Both gates passed -> token allows camera (default on), blocks screen_share (ask_first)
        \App\Models\LiveSessionPatient::where('live_session_id', $session->id)
            ->where('patient_id', $patient->id)
            ->update(['approval_status' => 'approved', 'approved_at' => now()]);

        $res = $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/join-token");
        $res->assertStatus(200)
            ->assertJsonPath('data.token', 'jwt_patient')
            ->assertJsonPath('data.participant.can_publish_video', true)
            ->assertJsonPath('data.participant.can_publish_screen', false)
            ->assertJsonPath('data.session_settings.patients_can_share_camera', true)
            ->assertJsonPath('data.session_settings.screen_share_mode', 'ask_first');
    }

    public function test_admin_can_toggle_camera_and_session_media_settings()
    {
        \Illuminate\Support\Facades\Event::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);

        $session = LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Media Settings Session',
            'status' => 'live',
            'patients_can_share_camera' => true,
            'screen_share_mode' => 'ask_first',
            'livekit_room_name' => 'room_media',
        ]);

        $participant = \App\Models\LiveParticipant::create([
            'live_session_id' => $session->id,
            'user_id' => $patient->id,
            'role' => 'patient',
            'anonymous_label' => 'Participant 1',
            'livekit_identity' => 'participant_cam',
            'status' => 'connected',
            'can_publish_audio' => false,
            'can_publish_video' => true,
            'can_publish_screen' => false,
            'joined_at' => now(),
        ]);

        $this->mock(\App\Services\LiveKitService::class, function ($mock) {
            $mock->shouldReceive('updateParticipantPermissions')->twice();
            $mock->shouldReceive('mutePublishedTrackBySource')->twice()->andReturn(true);
        });

        // Non-admin cannot change camera or media settings
        $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/participants/{$participant->id}/camera", [
            'allowed' => false,
        ])->assertStatus(403);

        $this->actingAs($patient)->putJson("/api/v1/live-sessions/{$session->id}/media-settings", [
            'patients_can_share_camera' => false,
        ])->assertStatus(403);

        // Admin disables single participant's camera
        $this->actingAs($admin)->postJson("/api/v1/live-sessions/{$session->id}/participants/{$participant->id}/camera", [
            'allowed' => false,
        ])->assertStatus(200);
        $this->assertFalse($participant->fresh()->can_publish_video);

        // Admin switches session camera off + screen share open
        $this->actingAs($admin)->putJson("/api/v1/live-sessions/{$session->id}/media-settings", [
            'patients_can_share_camera' => false,
            'screen_share_mode' => 'open',
        ])->assertStatus(200)
            ->assertJsonPath('data.patients_can_share_camera', false)
            ->assertJsonPath('data.screen_share_mode', 'open');

        $this->assertFalse($participant->fresh()->can_publish_video);
        $this->assertTrue($participant->fresh()->can_publish_screen);
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\LiveParticipantPermissionsUpdatedEvent::class);
    }

    public function test_screen_share_ask_first_approve_deny_and_force_stop_flow()
    {
        \Illuminate\Support\Facades\Event::fake();

        $admin = User::factory()->create(['role' => 'admin']);
        $patient = User::factory()->create(['role' => 'patient']);

        $session = LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Screen Share Session',
            'status' => 'live',
            'screen_share_mode' => 'ask_first',
            'livekit_room_name' => 'room_share',
        ]);

        $participant = \App\Models\LiveParticipant::create([
            'live_session_id' => $session->id,
            'user_id' => $patient->id,
            'role' => 'patient',
            'anonymous_label' => 'Participant 1',
            'livekit_identity' => 'participant_share',
            'status' => 'connected',
            'can_publish_audio' => false,
            'can_publish_video' => true,
            'can_publish_screen' => false,
            'joined_at' => now(),
        ]);

        $this->mock(\App\Services\LiveKitService::class, function ($mock) {
            $mock->shouldReceive('updateParticipantPermissions')->twice();
            $mock->shouldReceive('mutePublishedTrackBySource')->twice()->andReturn(true);
        });

        // Patient requests screen share in ask_first mode
        $reqRes = $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/screen-share/request");
        $reqRes->assertStatus(200)->assertJsonPath('data.status', 'pending');
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\LiveScreenShareRequestEvent::class);

        $shareReq = \App\Models\LiveScreenShareRequest::where('participant_id', $participant->id)->firstOrFail();

        // Patient cannot view queue or approve own request
        $this->actingAs($patient)->getJson("/api/v1/live-sessions/{$session->id}/screen-share-queue")->assertStatus(403);
        $this->actingAs($patient)->postJson("/api/v1/screen-share-requests/{$shareReq->id}/approve")->assertStatus(403);

        // Admin views queue
        $this->actingAs($admin)->getJson("/api/v1/live-sessions/{$session->id}/screen-share-queue")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Admin approves -> grants screen share in DB & LiveKit
        $this->actingAs($admin)->postJson("/api/v1/screen-share-requests/{$shareReq->id}/approve")
            ->assertStatus(200);
        $this->assertTrue($participant->fresh()->can_publish_screen);
        $this->assertEquals('approved', $shareReq->fresh()->status);

        // Admin force-stops -> revokes screen share in DB & LiveKit
        $this->actingAs($admin)->postJson("/api/v1/live-sessions/{$session->id}/participants/{$participant->id}/screen-share/stop")
            ->assertStatus(200);
        $this->assertFalse($participant->fresh()->can_publish_screen);
        $this->assertEquals('revoked', $shareReq->fresh()->status);
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\LiveScreenShareResolvedEvent::class);

        // Patient requests again and admin denies
        $reqRes2 = $this->actingAs($patient)->postJson("/api/v1/live-sessions/{$session->id}/screen-share/request");
        $reqRes2->assertStatus(200);
        $shareReq2 = \App\Models\LiveScreenShareRequest::where('participant_id', $participant->id)
            ->where('status', 'pending')
            ->firstOrFail();
        $this->actingAs($admin)->postJson("/api/v1/screen-share-requests/{$shareReq2->id}/deny")
            ->assertStatus(200);
        $this->assertEquals('denied', $shareReq2->fresh()->status);
        $this->assertFalse($participant->fresh()->can_publish_screen);
    }

    public function test_join_token_rewrites_loopback_livekit_host_for_mobile_clients()
    {
        config(['services.livekit.ws_url' => 'ws://127.0.0.1:7880']);

        $admin = User::factory()->create(['role' => 'admin']);
        $session = LiveSession::create([
            'admin_id' => $admin->id,
            'title' => 'Mobile Host Session',
            'status' => 'live',
            'livekit_room_name' => 'room_mobile_host',
        ]);

        $this->mock(\App\Services\LiveKitService::class, function ($mock) {
            $mock->shouldReceive('createRoom')->once();
            $mock->shouldReceive('createAccessToken')->once()->andReturn('jwt_mobile');
        });

        $this->actingAs($admin)
            ->postJson("http://10.0.2.2:8000/api/v1/live-sessions/{$session->id}/join-token")
            ->assertStatus(200)
            ->assertJsonPath('data.livekit_url', 'ws://10.0.2.2:7880');
    }
}
