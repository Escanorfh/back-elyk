<?php

namespace App\Services;

use Agence104\LiveKit\AccessToken;
use Agence104\LiveKit\AccessTokenOptions;
use Agence104\LiveKit\RoomCreateOptions;
use Agence104\LiveKit\RoomServiceClient;
use Agence104\LiveKit\VideoGrant;
use Livekit\ParticipantPermission;
use Livekit\TrackSource;

class LiveKitService
{
    protected RoomServiceClient $client;

    protected string $apiKey;

    protected string $apiSecret;

    public function __construct()
    {
        $url = config('services.livekit.url', 'http://localhost:7880');
        $this->apiKey = config('services.livekit.api_key', 'devkey');
        $this->apiSecret = config('services.livekit.api_secret', 'super_secret_key_that_is_at_least_32_bytes_long');

        $this->client = new RoomServiceClient($url, $this->apiKey, $this->apiSecret);
    }

    public function createRoom(string $roomName)
    {
        $createOptions = (new RoomCreateOptions())
            ->setName($roomName)
            ->setEmptyTimeout(10 * 60)
            ->setMaxParticipants(100);

        return $this->client->createRoom($createOptions);
    }

    public function deleteRoom(string $roomName)
    {
        // الـ SDK يتوقع اسم الغرفة نصاً (يبني الـ Request داخلياً).
        return $this->client->deleteRoom($roomName);
    }

    public function createAccessToken(
        string $roomName,
        string $identity,
        string $name,
        bool $canPublishAudio,
        bool $canPublishVideo,
        bool $canPublishScreen = false,
    ) {
        $tokenOptions = (new AccessTokenOptions())
            ->setIdentity($identity)
            ->setName($name);

        $sources = $this->sourceNames($canPublishAudio, $canPublishVideo, $canPublishScreen);

        $videoGrant = (new VideoGrant())
            ->setRoomJoin()
            ->setRoomName($roomName)
            ->setCanPublish(! empty($sources))
            ->setCanPublishData(true)
            ->setCanSubscribe(true)
            ->setCanPublishSources($sources);

        return (new AccessToken($this->apiKey, $this->apiSecret))
            ->init($tokenOptions)
            ->setGrant($videoGrant)
            ->toJwt();
    }

    public function updateParticipantPermissions(
        string $roomName,
        string $identity,
        bool $canPublishAudio,
        ?bool $canPublishVideo = null,
        ?bool $canPublishScreen = null,
    ) {
        $allowVideo = $canPublishVideo ?? false;
        $allowScreen = $canPublishScreen ?? false;
        $canPublish = $canPublishAudio || $allowVideo || $allowScreen;

        $permData = [
            'can_publish' => $canPublish,
            'can_subscribe' => true,
            'can_publish_data' => true,
        ];

        if ($canPublishVideo !== null || $canPublishScreen !== null) {
            $permData['can_publish_sources'] = $this->sourceEnums(
                $canPublishAudio,
                $allowVideo,
                $allowScreen,
            );
        }

        $permission = new ParticipantPermission($permData);

        try {
            return $this->client->updateParticipant($roomName, $identity, null, $permission);
        } catch (\Throwable $e) {
            \Log::error('LiveKit Permission Update Failed: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Mute any published tracks of a given TrackSource for a participant
     * (used for doctor camera-off and screen-share force-stop).
     */
    public function mutePublishedTrackBySource(
        string $roomName,
        string $identity,
        int $trackSource,
        bool $muted = true,
    ): bool {
        try {
            $info = $this->client->getParticipant($roomName, $identity);
            $matched = false;
            foreach ($info->getTracks() as $track) {
                if ((int) $track->getSource() === $trackSource) {
                    $this->client->mutePublishedTrack($roomName, $identity, $track->getSid(), $muted);
                    $matched = true;
                }
            }

            return $matched;
        } catch (\Throwable $e) {
            \Log::warning('LiveKit mutePublishedTrackBySource failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * @return list<string>
     */
    protected function sourceNames(bool $audio, bool $video, bool $screen): array
    {
        $sources = [];
        if ($audio) {
            $sources[] = 'microphone';
        }
        if ($video) {
            $sources[] = 'camera';
        }
        if ($screen) {
            $sources[] = 'screen_share';
            $sources[] = 'screen_share_audio';
        }

        return $sources;
    }

    /**
     * @return list<int>
     */
    protected function sourceEnums(bool $audio, bool $video, bool $screen): array
    {
        $sources = [];
        if ($audio) {
            $sources[] = TrackSource::MICROPHONE;
        }
        if ($video) {
            $sources[] = TrackSource::CAMERA;
        }
        if ($screen) {
            $sources[] = TrackSource::SCREEN_SHARE;
            $sources[] = TrackSource::SCREEN_SHARE_AUDIO;
        }

        return $sources;
    }
}
