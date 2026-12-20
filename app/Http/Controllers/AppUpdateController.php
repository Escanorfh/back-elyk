<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class AppUpdateController extends Controller
{
    /**
     * GET /api/v1/app/update
     *
     * Authenticated-only endpoint returning both:
     * 1. Verified frontend release manifest (strict HTTPS + allowlisted host + 64-hex SHA-256).
     * 2. Backend release metadata (`backend_version`, `notes`, `min_client_build`), so
     *    backend-only or combined backend+frontend deployments are accurately reported.
     */
    public function show(Request $request): JsonResponse
    {
        $backendMeta = $this->backendMetadata();
        $minClientBuild = max(0, (int) (AppSetting::getValue('min_client_build')
            ?? config('services.app_update.min_client_build', 0)));

        $manifestUrl = trim((string) config('services.app_update.manifest_url', ''));
        $allowedHosts = $this->allowedHosts();

        $sanitized = null;
        if ($manifestUrl !== '' && str_starts_with(strtolower($manifestUrl), 'https://')) {
            $manifestHost = strtolower((string) parse_url($manifestUrl, PHP_URL_HOST));
            if ($manifestHost !== '' && in_array($manifestHost, $allowedHosts, true)) {
                $sanitized = $this->fetchAndSanitize($manifestUrl, $allowedHosts);
            }
        }

        if ($sanitized === null) {
            if ($backendMeta['version'] === '') {
                return response()->json(['message' => 'Could not fetch update manifest.'], 502);
            }

            return response()
                ->json([
                    'schema' => 'aalyk.downloads.v1',
                    'versionName' => '',
                    'buildNumber' => 0,
                    'minBuildNumber' => $minClientBuild,
                    'releases' => [],
                    'backend' => $backendMeta,
                ], 200)
                ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
        }

        $sanitized['minBuildNumber'] = max((int) ($sanitized['minBuildNumber'] ?? 0), $minClientBuild);
        $sanitized['backend'] = $backendMeta;

        return response()
            ->json($sanitized, 200)
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    /**
     * @param  list<string>  $allowedHosts
     * @return array<string, mixed>|null
     */
    protected function fetchAndSanitize(string $manifestUrl, array $allowedHosts): ?array
    {
        try {
            $url = $manifestUrl.(str_contains($manifestUrl, '?') ? '&' : '?').'_t='.now()->timestamp;
            $response = Http::timeout(10)
                ->withOptions(['allow_redirects' => false])
                ->acceptJson()
                ->withHeaders(['Cache-Control' => 'no-cache'])
                ->get($url);

            if (! $response->successful()) {
                return null;
            }

            $raw = $response->json();
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($raw) || ($raw['schema'] ?? null) !== 'aalyk.downloads.v1') {
            return null;
        }

        return $this->sanitizeManifest($raw, $manifestUrl, $allowedHosts);
    }

    /**
     * @return array{version: string, notes: string, updated_at: ?string}
     */
    protected function backendMetadata(): array
    {
        $version = trim((string) (AppSetting::getValue('backend_version')
            ?? config('services.app_update.backend_version', '1.0.0')));
        $notes = trim((string) (AppSetting::getValue('backend_notes')
            ?? config('services.app_update.backend_notes', '')));

        return [
            'version' => $version,
            'notes' => $notes,
            'updated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $allowedHosts
     * @return array<string, mixed>|null
     */
    protected function sanitizeManifest(array $raw, string $manifestUrl, array $allowedHosts): ?array
    {
        $releases = $raw['releases'] ?? null;
        if (! is_array($releases)) {
            return null;
        }

        $baseUrl = substr($manifestUrl, 0, (int) strrpos($manifestUrl, '/') + 1);
        $cleanReleases = [];

        foreach ($releases as $release) {
            if (! is_array($release) || ! is_string($release['tag'] ?? null)) {
                continue;
            }
            $files = $release['files'] ?? null;
            if (! is_array($files)) {
                continue;
            }
            $cleanFiles = [];
            foreach ($files as $file) {
                if (! is_array($file)) {
                    continue;
                }
                $sha = strtolower((string) ($file['sha256'] ?? ''));
                $fileUrl = (string) ($file['url'] ?? '');
                if (! preg_match('/^[a-f0-9]{64}$/', $sha) || $fileUrl === '') {
                    continue;
                }
                $resolved = str_starts_with(strtolower($fileUrl), 'https://')
                    ? $fileUrl
                    : $baseUrl.ltrim(str_replace('./', '', $fileUrl), '/');

                if (! $this->isTrustedFileUrl($resolved, $allowedHosts)) {
                    continue;
                }
                $file['url'] = $resolved;
                $file['sha256'] = $sha;
                $cleanFiles[] = $file;
            }

            if ($cleanFiles === []) {
                continue;
            }

            $release['files'] = $cleanFiles;
            $cleanReleases[] = $release;
        }

        if ($cleanReleases === []) {
            return null;
        }

        return [
            'schema' => 'aalyk.downloads.v1',
            'versionName' => (string) ($raw['versionName'] ?? ''),
            'buildNumber' => (int) ($raw['buildNumber'] ?? 0),
            'minBuildNumber' => (int) ($raw['minBuildNumber'] ?? 0),
            'releases' => $cleanReleases,
        ];
    }

    /**
     * @param  list<string>  $allowedHosts
     */
    protected function isTrustedFileUrl(string $url, array $allowedHosts): bool
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (($parts['user'] ?? '') !== '' || ($parts['pass'] ?? '') !== '') {
            return false;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host !== '' && in_array($host, $allowedHosts, true);
    }

    /**
     * @return list<string>
     */
    protected function allowedHosts(): array
    {
        $raw = (string) config('services.app_update.allowed_hosts', 'escanorfh.github.io');
        $hosts = array_filter(array_map(
            fn ($h) => strtolower(trim($h)),
            explode(',', $raw)
        ));

        return array_values($hosts);
    }
}
