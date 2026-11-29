<?php

namespace App\Services;

use App\Events\DesktopReleasePublished;
use App\Models\DesktopRelease;
use App\Models\DesktopReleaseArtifact;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use RuntimeException;
use Throwable;

/**
 * Stores signed desktop update bundles and answers the Tauri updater.
 * Only an administrator's publish action makes a version visible to clients.
 */
final class DesktopReleaseService
{
    /** Platforms a release artifact can be uploaded for. */
    public const PLATFORMS = ['windows-x86_64-nsis', 'linux-x86_64-deb', 'darwin-aarch64-app', 'darwin-x86_64-app'];

    /** Platforms a client asks for, mapped to the stored artifact platform. */
    public const REQUEST_PLATFORMS = [
        'windows-x86_64-nsis' => 'windows-x86_64-nsis',
        'linux-x86_64-deb' => 'linux-x86_64-deb',
        // macOS bundles are built per architecture: the app ships a native Node runtime.
        'darwin-aarch64-app' => 'darwin-aarch64-app',
        'darwin-x86_64-app' => 'darwin-x86_64-app',
    ];

    public const PLATFORM_LABELS = [
        'windows-x86_64-nsis' => 'Windows (x64, NSIS)',
        'linux-x86_64-deb' => 'Linux (x64, DEB)',
        'darwin-aarch64-app' => 'macOS (Apple Silicon)',
        'darwin-x86_64-app' => 'macOS (Intel)',
    ];

    public const VERSION_PATTERN = '/\A(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,5})\.(0|[1-9]\d{0,5})\z/';

    /** @return array{int, int, int}|null */
    public static function parseVersion(string $version): ?array
    {
        if (preg_match(self::VERSION_PATTERN, $version, $match) !== 1) {
            return null;
        }

        return [(int) $match[1], (int) $match[2], (int) $match[3]];
    }

    public static function compareVersions(string $left, string $right): int
    {
        $a = self::parseVersion($left) ?? throw new RuntimeException('invalid_version');
        $b = self::parseVersion($right) ?? throw new RuntimeException('invalid_version');

        return $a <=> $b;
    }

    public function directory(): string
    {
        return rtrim((string) config('luczor.desktop_releases.directory'), '/\\');
    }

    public function maxChunkBytes(): int
    {
        return max(1, (int) config('luczor.desktop_releases.max_chunk_bytes', 8 * 1024 * 1024));
    }

    private function partPath(DesktopRelease $release, string $platform): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.'uploads'.DIRECTORY_SEPARATOR.$release->id.'-'.$platform.'.part';
    }

    public function artifactPath(string $sha256): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.$sha256;
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0770, true) && ! is_dir($directory)) {
            throw new RuntimeException('desktop_release_storage_unavailable');
        }
    }

    /**
     * Appends one chunk. Returns [accepted, size]: when not accepted, size is
     * the current part size the uploader has to resume from.
     *
     * @return array{bool, int}
     */
    public function appendChunk(DesktopRelease $release, string $platform, int $offset, string $bytes): array
    {
        $path = $this->partPath($release, $platform);
        $this->ensureDirectory(dirname($path));
        $handle = fopen($path, 'c+b');
        if ($handle === false) {
            throw new RuntimeException('desktop_release_storage_unavailable');
        }
        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException('desktop_release_storage_unavailable');
            }
            if ($offset === 0) {
                ftruncate($handle, 0);
            }
            $size = (int) fstat($handle)['size'];
            if ($offset !== $size) {
                return [false, $size];
            }
            fseek($handle, $size);
            if ($bytes !== '' && fwrite($handle, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('desktop_release_storage_unavailable');
            }
            fflush($handle);

            return [true, $size + strlen($bytes)];
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Verifies the uploaded part and records it as the platform's artifact.
     *
     * @return array{DesktopReleaseArtifact|null, string|null} artifact or error code
     */
    public function completeUpload(DesktopRelease $release, string $platform, string $filename, int $size, string $sha256, string $signature): array
    {
        $part = $this->partPath($release, $platform);
        clearstatcache(true, $part);
        if (! is_file($part) || is_link($part)) {
            return [null, 'upload_missing'];
        }
        if (filesize($part) !== $size) {
            return [null, 'size_mismatch'];
        }
        if (! hash_equals($sha256, (string) hash_file('sha256', $part))) {
            return [null, 'sha256_mismatch'];
        }
        $target = $this->artifactPath($sha256);
        if (is_file($target) && hash_equals($sha256, (string) hash_file('sha256', $target))) {
            unlink($part);
        } elseif (! rename($part, $target)) {
            throw new RuntimeException('desktop_release_storage_unavailable');
        }

        $artifact = DB::transaction(function () use ($release, $platform, $filename, $size, $sha256, $signature) {
            $existing = $release->artifacts()->where('platform', $platform)->lockForUpdate()->first();
            $previousHash = $existing?->sha256;
            $artifact = $release->artifacts()->updateOrCreate(
                ['platform' => $platform],
                ['filename' => $filename, 'size' => $size, 'sha256' => $sha256, 'signature' => $signature],
            );
            if ($previousHash !== null && $previousHash !== $sha256) {
                DB::afterCommit(fn () => $this->deleteUnreferenced($previousHash));
            }

            return $artifact;
        });

        return [$artifact, null];
    }

    private function deleteUnreferenced(string $sha256): void
    {
        if (DesktopReleaseArtifact::query()->where('sha256', $sha256)->exists()) {
            return;
        }
        $path = $this->artifactPath($sha256);
        if (is_file($path) && ! is_link($path)) {
            @unlink($path);
        }
    }

    /** Highest published release newer than $current that ships the platform. */
    public function latestFor(string $storedPlatform, string $current): ?array
    {
        $candidates = DesktopRelease::query()
            ->where('status', DesktopRelease::STATUS_PUBLISHED)
            ->with(['artifacts' => fn ($query) => $query->where('platform', $storedPlatform)])
            ->get()
            ->filter(fn (DesktopRelease $release) => $release->artifacts->isNotEmpty()
                && self::parseVersion($release->version) !== null
                && self::compareVersions($release->version, $current) > 0)
            ->sort(fn (DesktopRelease $a, DesktopRelease $b) => self::compareVersions($b->version, $a->version));

        /** @var DesktopRelease|null $release */
        $release = $candidates->first();
        if ($release === null) {
            return null;
        }
        /** @var DesktopReleaseArtifact $artifact */
        $artifact = $release->artifacts->first();

        return [
            'version' => $release->version,
            'notes' => $release->notes,
            'pub_date' => ($release->published_at ?? $release->updated_at)->toRfc3339String(),
            'url' => URL::temporarySignedRoute(
                'api.v1.desktop.update.download',
                now()->addMinutes(max(1, (int) config('luczor.desktop_releases.download_url_ttl_minutes', 120))),
                ['sha256' => $artifact->sha256],
            ),
            'signature' => $artifact->signature,
            'mode' => $release->mode,
        ];
    }

    /** Artifact of a currently published release with this content hash. */
    public function publishedArtifact(string $sha256): ?DesktopReleaseArtifact
    {
        return DesktopReleaseArtifact::query()
            ->where('sha256', $sha256)
            ->whereHas('release', fn ($query) => $query->where('status', DesktopRelease::STATUS_PUBLISHED))
            ->latest('id')
            ->first();
    }

    public function publish(DesktopRelease $release, User $user, string $mode, ?string $notes): void
    {
        DB::transaction(function () use ($release, $user, $mode, $notes) {
            $release->forceFill([
                'status' => DesktopRelease::STATUS_PUBLISHED,
                'mode' => $mode,
                'notes' => $notes,
                'published_at' => now(),
                'published_by' => $user->id,
                'withdrawn_at' => null,
            ])->save();
        });
        try {
            DesktopReleasePublished::dispatch($release->version, $release->mode);
        } catch (Throwable) {
            // Publication is durable; clients still find it on their next periodic check.
            Log::warning('Desktop release wake-up unavailable; clients fall back to periodic update checks.');
        }
    }

    public function withdraw(DesktopRelease $release): void
    {
        $release->forceFill(['status' => DesktopRelease::STATUS_WITHDRAWN, 'withdrawn_at' => now()])->save();
    }
}
