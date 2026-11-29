<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\DesktopReleaseService;

/** Serves a published update bundle through a short-lived signed URL. */
final class DesktopReleaseDownloadController extends Controller
{
    public function __invoke(string $sha256, DesktopReleaseService $releases)
    {
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $sha256) === 1, 404);
        $artifact = $releases->publishedArtifact($sha256);
        abort_if($artifact === null, 404);
        $root = realpath($releases->directory());
        abort_unless($root !== false, 404);
        $path = $root.DIRECTORY_SEPARATOR.$sha256;
        abort_unless(! is_link($path) && is_file($path) && is_readable($path), 404);

        return response()->file($path, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.addcslashes($artifact->filename, '"\\').'"',
            'Cache-Control' => 'private, max-age=0, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
