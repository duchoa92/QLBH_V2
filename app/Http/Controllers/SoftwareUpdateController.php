<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class SoftwareUpdateController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $this->authorizeSettings($request);

        $current = $this->currentRelease();
        $repo = trim((string) setting('software_update_repository', $current['repository']));
        $branch = trim((string) setting('software_update_branch', $current['branch'])) ?: 'main';
        $parsed = $this->parseRepository($repo);

        if (! $parsed) {
            return response()->json([
                'configured' => false,
                'repository' => $repo,
                'branch' => $branch,
                'current' => $current,
                'has_token' => filled(setting('software_update_token')),
            ]);
        }

        $cacheKey = 'software_update.latest.'.sha1(strtolower($parsed['owner'].'/'.$parsed['repo']));
        try {
            $fetchRelease = function () use ($parsed): array {
                $response = $this->githubRequest("https://api.github.com/repos/{$parsed['owner']}/{$parsed['repo']}/releases/latest");
                if ($response->status() === 404) {
                    throw new \RuntimeException('Không tìm thấy bản phát hành. Kiểm tra repo, quyền truy cập và đã tạo GitHub Release chưa.');
                }
                if ($response->status() === 401 || $response->status() === 403) {
                    throw new \RuntimeException('GitHub từ chối truy cập. Kiểm tra quyền đọc repo và GitHub token.');
                }
                $response->throw();
                $json = $response->json();
                if (! is_array($json) || blank($json['tag_name'] ?? null)) {
                    throw new \RuntimeException('GitHub chưa trả về tag phiên bản hợp lệ.');
                }

                $ubuntuAsset = collect($json['assets'] ?? [])->first(fn (array $asset) => str_contains(strtolower((string) ($asset['name'] ?? '')), 'ubuntu-server.tar.gz'));
                $tagCommit = null;
                $tagPath = rawurlencode((string) $json['tag_name']);
                $tagResponse = $this->githubRequest("https://api.github.com/repos/{$parsed['owner']}/{$parsed['repo']}/git/ref/tags/{$tagPath}");
                if ($tagResponse->successful()) {
                    $tagObject = $tagResponse->json('object');
                    $tagCommit = $tagObject['sha'] ?? null;
                    if (($tagObject['type'] ?? null) === 'tag' && $tagCommit) {
                        $annotated = $this->githubRequest("https://api.github.com/repos/{$parsed['owner']}/{$parsed['repo']}/git/tags/{$tagCommit}");
                        if ($annotated->successful()) $tagCommit = $annotated->json('object.sha') ?: $tagCommit;
                    }
                }
                return [
                    'tag' => (string) $json['tag_name'],
                    'name' => (string) ($json['name'] ?? $json['tag_name']),
                    'url' => (string) ($json['html_url'] ?? "https://github.com/{$parsed['owner']}/{$parsed['repo']}/releases"),
                    'published_at' => $json['published_at'] ?? null,
                    'ubuntu_download_url' => $ubuntuAsset['browser_download_url'] ?? null,
                    'tag_commit' => $tagCommit,
                ];
            };
            $release = $request->boolean('refresh')
                ? $fetchRelease()
                : Cache::remember($cacheKey, now()->addMinutes(20), $fetchRelease);

            $currentVersion = $this->versionNumber($current['version']);
            $latestVersion = $this->versionNumber($release['tag']);
            $hasUpdate = $currentVersion !== null && $latestVersion !== null
                ? version_compare($latestVersion, $currentVersion, '>')
                : null;
            if ($hasUpdate === null && filled($current['commit']) && filled($release['tag_commit'])) {
                $compare = $this->githubRequest("https://api.github.com/repos/{$parsed['owner']}/{$parsed['repo']}/compare/{$release['tag_commit']}...{$current['commit']}");
                if ($compare->successful()) {
                    $hasUpdate = in_array($compare->json('status'), ['behind', 'diverged'], true);
                }
            }

            return response()->json([
                'configured' => true,
                'repository' => $repo,
                'branch' => $branch,
                'current' => $current,
                'latest' => $release,
                'has_update' => $hasUpdate,
                'message' => $hasUpdate === null ? $this->unknownReason($current, $release) : null,
                'has_token' => filled(setting('software_update_token')),
            ]);
        } catch (Throwable $exception) {
            report($exception);
            return response()->json([
                'configured' => true,
                'repository' => $repo,
                'branch' => $branch,
                'current' => $current,
                'has_token' => filled(setting('software_update_token')),
                'message' => Str::limit($exception->getMessage(), 300),
            ], 422);
        }
    }

    public function save(Request $request): JsonResponse
    {
        $this->authorizeSettings($request);
        $data = $request->validate([
            'repository' => ['required', 'string', 'max:255'],
            'branch' => ['required', 'string', 'max:120', 'regex:/^[A-Za-z0-9][A-Za-z0-9._\/-]*$/', 'not_regex:/\.\./'],
            'token' => ['nullable', 'string', 'max:500'],
            'clear_token' => ['nullable', 'boolean'],
        ]);
        $parsed = $this->parseRepository($data['repository']);
        if (! $parsed) {
            return response()->json(['message' => 'Nhập URL GitHub dạng https://github.com/owner/repository hoặc git@github.com:owner/repository.git.'], 422);
        }

        $canonical = "https://github.com/{$parsed['owner']}/{$parsed['repo']}";
        Setting::set('software_update_repository', $canonical);
        Setting::set('software_update_branch', trim($data['branch']));
        if (! empty($data['clear_token']) && blank($data['token'] ?? null)) {
            Setting::forget('software_update_token');
        } elseif (filled($data['token'] ?? null)) {
            Setting::set('software_update_token', Crypt::encryptString(trim($data['token'])));
        }

        Cache::forget('software_update.latest.'.sha1(strtolower($parsed['owner'].'/'.$parsed['repo'])));
        return response()->json(['saved' => true, 'has_token' => filled(setting('software_update_token'))]);
    }

    private function authorizeSettings(Request $request): void
    {
        abort_unless($request->user()?->can('settings.edit'), 403);
    }

    private function currentRelease(): array
    {
        $path = base_path('release.json');
        $metadata = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $metadata = is_array($metadata) ? $metadata : [];
        return [
            'version' => (string) ($metadata['version'] ?? config('app.version', 'dev')),
            'commit' => (string) (($metadata['commit'] ?? '') ?: $this->gitCommit()),
            'built_at' => $metadata['built_at'] ?? null,
            'repository' => (string) ($metadata['repository'] ?? ''),
            'branch' => (string) ($metadata['branch'] ?? 'main'),
        ];
    }

    /** Đọc commit đang chạy trực tiếp từ .git (khi cài bằng git, không có release.json). */
    private function gitCommit(): string
    {
        $git = base_path('.git');
        $head = is_file($git.'/HEAD') ? trim((string) @file_get_contents($git.'/HEAD')) : '';
        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            if (is_file($git.'/'.$ref)) {
                $head = trim((string) @file_get_contents($git.'/'.$ref));
            } else {
                $packed = is_file($git.'/packed-refs') ? (string) @file_get_contents($git.'/packed-refs') : '';
                $head = preg_match('#^([0-9a-f]{40}) '.preg_quote($ref, '#').'\r?$#m', $packed, $m) ? $m[1] : '';
            }
        }
        return preg_match('/^[0-9a-f]{40}$/', $head) ? $head : '';
    }

    private function unknownReason(array $current, array $release): string
    {
        if ($current['commit'] === '') {
            return 'Bản đang chạy không có release.json hoặc thư mục .git nên không xác định được phiên bản.';
        }
        if (blank($release['tag_commit'])) {
            return "Không đọc được commit của tag {$release['tag']} trên GitHub.";
        }
        return 'GitHub không so sánh được commit đang chạy với tag '.$release['tag'].'. Kiểm tra commit này đã được push lên GitHub chưa.';
    }

    private function versionNumber(string $version): ?string
    {
        $version = ltrim(trim($version), 'vV');
        if (! preg_match('/^\d+\.\d+\.\d+(?:[-+][A-Za-z0-9.-]+)?$/', $version)) return null;
        return $version;
    }

    private function parseRepository(string $repository): ?array
    {
        $repository = trim($repository);
        if (preg_match('#^https://github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?/?$#i', $repository, $matches)
            || preg_match('#^git@github\.com:([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?$#i', $repository, $matches)) {
            return ['owner' => $matches[1], 'repo' => $matches[2]];
        }
        return null;
    }

    private function storedToken(): string
    {
        $value = (string) setting('software_update_token', '');
        if ($value === '') return '';
        try { return Crypt::decryptString($value); } catch (Throwable) { return ''; }
    }

    private function githubRequest(string $url): \Illuminate\Http\Client\Response
    {
        $request = Http::acceptJson()
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->timeout(10);
        $token = $this->storedToken();
        if ($token !== '') $request = $request->withToken($token);
        return $request->get($url);
    }
}