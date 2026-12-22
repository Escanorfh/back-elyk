<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AppUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_client_cannot_query_app_update_route(): void
    {
        $this->getJson('/api/v1/app/update')->assertStatus(401);
        $this->get('/api/v1/app/update')->assertStatus(401);
    }

    public function test_authenticated_app_update_strips_untrusted_hosts_and_invalid_hashes(): void
    {
        config([
            'services.app_update.manifest_url' => 'https://escanorfh.github.io/alyk-web/downloads.json',
            'services.app_update.allowed_hosts' => 'escanorfh.github.io',
        ]);

        Http::fake([
            'https://escanorfh.github.io/*' => Http::response([
                'schema' => 'aalyk.downloads.v1',
                'versionName' => '1.2.9',
                'buildNumber' => 2012,
                'minBuildNumber' => 0,
                'releases' => [
                    [
                        'tag' => 'v1.2.9',
                        'versionName' => '1.2.9',
                        'buildNumber' => 2012,
                        'notes' => 'Security release',
                        'files' => [
                            [
                                'name' => 'trusted.apk',
                                'url' => 'downloads/trusted.apk',
                                'sha256' => str_repeat('a', 64),
                                'size' => 1024,
                                'buildNumber' => 2012,
                                'versionCode' => 4012,
                            ],
                            [
                                'name' => 'hijacked.apk',
                                'url' => 'https://evil.example/hijacked.apk',
                                'sha256' => str_repeat('b', 64),
                                'size' => 1024,
                                'buildNumber' => 2012,
                                'versionCode' => 4012,
                            ],
                            [
                                'name' => 'badhash.apk',
                                'url' => 'https://escanorfh.github.io/alyk-web/downloads/badhash.apk',
                                'sha256' => 'not-valid',
                                'size' => 1024,
                                'buildNumber' => 2012,
                                'versionCode' => 4012,
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $patient = User::factory()->create(['role' => 'patient']);

        $res = $this->actingAs($patient)->getJson('/api/v1/app/update');
        $res->assertStatus(200)
            ->assertJsonPath('versionName', '1.2.9')
            ->assertJsonCount(1, 'releases.0.files')
            ->assertJsonPath('releases.0.files.0.name', 'trusted.apk')
            ->assertJsonPath('releases.0.files.0.url', 'https://escanorfh.github.io/alyk-web/downloads/trusted.apk');
    }

    public function test_backend_only_update_succeeds_even_when_manifest_fetch_fails(): void
    {
        config([
            'services.app_update.manifest_url' => 'https://escanorfh.github.io/alyk-web/downloads.json',
            'services.app_update.allowed_hosts' => 'escanorfh.github.io',
            'services.app_update.backend_version' => '1.4.0',
            'services.app_update.backend_notes' => 'Session policy fixes',
            'services.app_update.min_client_build' => 2010,
        ]);

        Http::fake([
            'https://escanorfh.github.io/*' => Http::response([], 502),
        ]);

        $patient = User::factory()->create(['role' => 'patient']);

        $this->actingAs($patient)
            ->getJson('/api/v1/app/update')
            ->assertStatus(200)
            ->assertJsonPath('schema', 'aalyk.downloads.v1')
            ->assertJsonCount(0, 'releases')
            ->assertJsonPath('minBuildNumber', 2010)
            ->assertJsonPath('backend.version', '1.4.0')
            ->assertJsonPath('backend.notes', 'Session policy fixes');
    }

    public function test_backend_min_client_build_overrides_lower_manifest_minimum(): void
    {
        config([
            'services.app_update.manifest_url' => 'https://escanorfh.github.io/alyk-web/downloads.json',
            'services.app_update.allowed_hosts' => 'escanorfh.github.io',
            'services.app_update.backend_version' => '1.5.0',
            'services.app_update.min_client_build' => 2050,
        ]);

        Http::fake([
            'https://escanorfh.github.io/*' => Http::response([
                'schema' => 'aalyk.downloads.v1',
                'versionName' => '1.2.9',
                'buildNumber' => 2012,
                'minBuildNumber' => 2005,
                'releases' => [
                    [
                        'tag' => 'v1.2.9',
                        'versionName' => '1.2.9',
                        'buildNumber' => 2012,
                        'notes' => 'Client build',
                        'files' => [
                            [
                                'name' => 'trusted.apk',
                                'url' => 'downloads/trusted.apk',
                                'sha256' => str_repeat('a', 64),
                                'size' => 1024,
                                'buildNumber' => 2012,
                                'versionCode' => 4012,
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $patient = User::factory()->create(['role' => 'patient']);

        $this->actingAs($patient)
            ->getJson('/api/v1/app/update')
            ->assertStatus(200)
            ->assertJsonPath('minBuildNumber', 2050)
            ->assertJsonPath('backend.version', '1.5.0');
    }
}
