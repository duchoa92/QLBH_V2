<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

class SoftwareUpdateController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $this->authorizeSettings($request);

        $current = $this->currentRelease();
        $platform = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'ubuntu';
        $repo = trim((string) setting('software_update_repository', $current['repository']));
        $branch = trim((string) setting('software_update_branch', $current['branch'])) ?: 'main';
        $parsed = $this->parseRepository($repo);

        if (! $parsed) {
            return response()->json([
                'configured' => false,
                'repository' => $repo,
                'branch' => $branch,
                'current' => $current,
                'platform' => $platform,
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

                $ubuntuAsset = $this->releaseAsset($json, 'ubuntu');
                $windowsAsset = $this->releaseAsset($json, 'windows');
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
                    'windows_download_url' => $windowsAsset['browser_download_url'] ?? null,
                    'ubuntu_asset_api_url' => $ubuntuAsset['url'] ?? null,
                    'windows_asset_api_url' => $windowsAsset['url'] ?? null,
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
                'platform' => $platform,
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
                'platform' => $platform,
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

    public function uploadAndApply(Request $request): JsonResponse
    {
        $this->authorizeSettings($request);
        $data = $request->validate(['package' => ['required', 'file', 'max:524288']]);
        $platform = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'ubuntu';
        $file = $data['package'];
        $originalName = strtolower((string) $file->getClientOriginalName());
        $isZip = str_ends_with($originalName, '.zip');
        $isTarGz = str_ends_with($originalName, '.tar.gz') || str_ends_with($originalName, '.tgz');
        if ($platform === 'windows' && ! $isZip) {
            return response()->json(['message' => 'Máy chủ Windows chỉ nhận gói cập nhật .zip.'], 422);
        }
        if ($platform !== 'windows' && ! $isZip && ! $isTarGz) {
            return response()->json(['message' => 'Máy chủ Ubuntu nhận gói .tar.gz, .tgz hoặc .zip.'], 422);
        }

        $operationId = (string) Str::uuid();
        $directory = storage_path('app/software-updates/packages');
        if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
            return response()->json(['message' => 'Không tạo được thư mục tạm cập nhật.'], 500);
        }
        $extension = $isZip ? 'zip' : 'tar.gz';
        $packagePath = $directory.DIRECTORY_SEPARATOR.$operationId.'.'.$extension;
        $file->move($directory, basename($packagePath));

        try {
            $this->startUpdate($operationId, $packagePath, $platform);
            return response()->json(['operation_id' => $operationId], 202);
        } catch (Throwable $exception) {
            @unlink($packagePath);
            $this->writeFailedJob($operationId, $exception->getMessage());
            report($exception);
            return response()->json(['message' => Str::limit($exception->getMessage(), 300)], 422);
        }
    }

    public function applyLatest(Request $request): JsonResponse
    {
        $this->authorizeSettings($request);
        $repo = trim((string) setting('software_update_repository', ''));
        $parsed = $this->parseRepository($repo);
        abort_unless($parsed, 422, 'Chưa cấu hình kho GitHub.');
        $platform = PHP_OS_FAMILY === 'Windows' ? 'windows' : 'ubuntu';

        try {
            $latest = $this->githubRequest("https://api.github.com/repos/{$parsed['owner']}/{$parsed['repo']}/releases/latest");
            $latest->throw();
            $release = $latest->json();
            $asset = $this->releaseAsset($release, $platform);
            if (! $asset || blank($asset['url'] ?? null)) {
                $expected = $platform === 'windows' ? 'QLBH-Windows-Update.zip' : 'QLBH-Ubuntu-Server.tar.gz';
                return response()->json(['message' => "Release mới nhất chưa có gói runtime {$platform}. Hãy đính kèm asset {$expected} vào GitHub Release hoặc tải gói runtime lên ở mục Cập nhật từ file."], 422);
            }
            if ((int) ($asset['size'] ?? 0) > 512 * 1024 * 1024) {
                return response()->json(['message' => 'Gói phát hành vượt quá giới hạn cập nhật web 512 MB.'], 422);
            }

            $operationId = (string) Str::uuid();
            $directory = storage_path('app/software-updates/packages');
            if (! is_dir($directory) && ! mkdir($directory, 0750, true) && ! is_dir($directory)) {
                throw new \RuntimeException('Không tạo được thư mục tạm cập nhật.');
            }
            $extension = $platform === 'windows' ? 'zip' : 'tar.gz';
            $packagePath = $directory.DIRECTORY_SEPARATOR.$operationId.'.'.$extension;
            $download = Http::acceptJson()
                ->withHeaders(['Accept' => 'application/octet-stream', 'X-GitHub-Api-Version' => '2022-11-28'])
                ->timeout(900)->withOptions(['sink' => $packagePath]);
            if (($token = $this->storedToken()) !== '') $download = $download->withToken($token);
            $downloadResponse = $download->get($asset['url']);
            $downloadResponse->throw();
            if (! is_file($packagePath) || filesize($packagePath) < 1024 || filesize($packagePath) > 512 * 1024 * 1024) {
                throw new \RuntimeException('Tải gói cập nhật từ GitHub không đầy đủ.');
            }
            $this->startUpdate($operationId, $packagePath, $platform);
            return response()->json(['operation_id' => $operationId, 'version' => (string) ($release['tag_name'] ?? '')], 202);
        } catch (Throwable $exception) {
            if (isset($packagePath) && is_file($packagePath)) @unlink($packagePath);
            if (isset($operationId)) $this->writeFailedJob($operationId, $exception->getMessage());
            report($exception);
            return response()->json(['message' => Str::limit($exception->getMessage(), 300)], 422);
        }
    }

    public function job(Request $request, string $operation): JsonResponse
    {
        $this->authorizeSettings($request);
        abort_unless(preg_match('/^[0-9a-fA-F-]{36}$/', $operation), 404);
        $path = storage_path("app/software-updates/jobs/{$operation}.json");
        if (! is_file($path)) return response()->json(['state' => 'queued', 'message' => 'Đang khởi chạy tác vụ cập nhật…', 'percent' => 1]);
        $status = json_decode((string) file_get_contents($path), true);
        return response()->json(is_array($status) ? $status : ['state' => 'failed', 'message' => 'Không đọc được trạng thái cập nhật.', 'percent' => 100]);
    }

    private function startUpdate(string $operationId, string $packagePath, string $platform): void
    {
        $jobs = storage_path('app/software-updates/jobs');
        if (! is_dir($jobs) && ! mkdir($jobs, 0750, true) && ! is_dir($jobs)) throw new \RuntimeException('Không tạo được thư mục nhật ký cập nhật.');
        $statusPath = $jobs.DIRECTORY_SEPARATOR.$operationId.'.json';
        file_put_contents($statusPath, json_encode(['state' => 'queued', 'message' => 'Đang khởi chạy tác vụ cập nhật…', 'percent' => 1], JSON_UNESCAPED_UNICODE));

        if ($platform === 'windows') {
            $script = base_path('scripts/apply-windows-update.ps1');
            if (! is_file($script)) throw new \RuntimeException('Máy chủ Windows thiếu script cập nhật. Hãy cài bản mới bằng QLBH Manager trước.');
            $psQuote = static fn (string $value): string => "'".str_replace("'", "''", $value)."'";
            $taskName = 'QLBH Web Update '.$operationId;
            $psExe = (getenv('WINDIR') ?: 'C:\\Windows').'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
            $taskArguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "'.$script.'" -PackagePath "'.$packagePath.'" -OperationId "'.$operationId.'" -TaskName "'.$taskName.'"';
            $registration = '$action = New-ScheduledTaskAction -Execute '.$psQuote($psExe).' -Argument '.$psQuote($taskArguments).'; '
                .'$principal = New-ScheduledTaskPrincipal -UserId \'SYSTEM\' -LogonType ServiceAccount -RunLevel Highest; '
                .'$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit ([TimeSpan]::Zero); '
                .'Register-ScheduledTask -TaskName '.$psQuote($taskName).' -Action $action -Principal $principal -Settings $settings -Force | Out-Null; '
                .'Start-ScheduledTask -TaskName '.$psQuote($taskName);
            $encodedRegistration = base64_encode(mb_convert_encoding($registration, 'UTF-16LE', 'UTF-8'));
            $launcher = new Process([$psExe, '-NoProfile', '-NonInteractive', '-EncodedCommand', $encodedRegistration], base_path());
            $launcher->run();
            if (! $launcher->isSuccessful()) throw new \RuntimeException('Không khởi chạy được trình cập nhật Windows: '.Str::limit($launcher->getErrorOutput(), 200));
            return;
        }

        $helper = '/usr/local/sbin/qlbh-web-update';
        if (! is_executable($helper)) throw new \RuntimeException('Máy chủ Ubuntu chưa cài helper cập nhật web. Chạy sudo bash scripts/install-web-updater.sh một lần.');
        $command = 'nohup sudo -n '.escapeshellarg($helper).' apply '.escapeshellarg($operationId).' '.escapeshellarg($packagePath).' >/dev/null 2>&1 < /dev/null &';
        $process = Process::fromShellCommandline($command, base_path());
        $process->run();
    }

    private function writeFailedJob(string $operationId, string $message): void
    {
        $jobs = storage_path('app/software-updates/jobs');
        if (! is_dir($jobs) && ! @mkdir($jobs, 0750, true) && ! is_dir($jobs)) return;
        @file_put_contents($jobs.DIRECTORY_SEPARATOR.$operationId.'.json', json_encode([
            'state' => 'failed',
            'message' => Str::limit($message, 300),
            'percent' => 100,
            'updated_at' => now()->toIso8601String(),
        ], JSON_UNESCAPED_UNICODE));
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

    /** Tìm đúng gói runtime theo nền tảng, kể cả tên có tiền tố/chữ hoa khác nhau. */
    private function releaseAsset(array $release, string $platform): ?array
    {
        $assets = collect($release['assets'] ?? [])->filter(fn ($asset) => is_array($asset));
        if ($platform === 'windows') {
            return $assets->first(fn (array $asset) => preg_match('/windows[-_ ]update\.zip$/i', (string) ($asset['name'] ?? '')) === 1)
                ?? $assets->first(function (array $asset): bool {
                    $name = strtolower((string) ($asset['name'] ?? ''));
                    return str_contains($name, 'windows')
                        && preg_match('/\.zip$/i', $name) === 1
                        && ! preg_match('/setup|installer|source|源码/i', $name);
                });
        }

        return $assets->first(fn (array $asset) => preg_match('/ubuntu[-_ ]server\.(tar\.gz|tgz|zip)$/i', (string) ($asset['name'] ?? '')) === 1)
            ?? $assets->first(function (array $asset): bool {
                $name = strtolower((string) ($asset['name'] ?? ''));
                return preg_match('/(ubuntu|linux)/i', $name) === 1
                    && preg_match('/\.(tar\.gz|tgz|zip)$/i', $name) === 1
                    && ! preg_match('/source|源码/i', $name);
            });
    }
}
