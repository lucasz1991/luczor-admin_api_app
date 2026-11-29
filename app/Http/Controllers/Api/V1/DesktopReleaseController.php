<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DesktopRelease;
use App\Services\DesktopReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Release workflow uploads (drafts) and the Tauri updater check. */
final class DesktopReleaseController extends Controller
{
    public function __construct(private readonly DesktopReleaseService $releases) {}

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'version' => ['required', 'string', 'regex:'.DesktopReleaseService::VERSION_PATTERN],
            'notes' => ['nullable', 'string', 'max:20000'],
        ]);
        $release = DesktopRelease::query()->where('version', $data['version'])->first();
        if ($release !== null && ! $release->isDraft()) {
            return response()->json(['message' => 'Diese Version ist bereits freigegeben oder zurückgezogen.', 'status' => $release->status], 409);
        }
        $created = $release === null;
        if ($created) {
            $release = DesktopRelease::query()->create([
                'version' => $data['version'],
                'notes' => $data['notes'] ?? null,
                'status' => DesktopRelease::STATUS_DRAFT,
                'mode' => 'offer',
            ]);
        } elseif ($request->exists('notes')) {
            $release->forceFill(['notes' => $data['notes'] ?? null])->save();
        }

        return response()->json([
            'id' => $release->id,
            'version' => $release->version,
            'status' => $release->status,
            'mode' => $release->mode,
        ], $created ? 201 : 200);
    }

    public function chunk(Request $request, string $version, string $platform): JsonResponse
    {
        $release = $this->draftOrAbort($version, $platform);
        if ($release instanceof JsonResponse) {
            return $release;
        }
        $offset = $request->query('offset');
        if (! is_string($offset) || preg_match('/\A(0|[1-9]\d{0,15})\z/', $offset) !== 1) {
            return response()->json(['message' => 'offset muss eine nicht negative Ganzzahl sein.'], 422);
        }
        $max = $this->releases->maxChunkBytes();
        $declared = $request->header('Content-Length');
        if (is_numeric($declared) && (int) $declared > $max) {
            return response()->json(['message' => 'Teilstück zu groß.', 'max_chunk_bytes' => $max], 413);
        }
        $bytes = $request->getContent();
        if (strlen($bytes) > $max) {
            return response()->json(['message' => 'Teilstück zu groß.', 'max_chunk_bytes' => $max], 413);
        }
        [$accepted, $size] = $this->releases->appendChunk($release, $platform, (int) $offset, $bytes);
        if (! $accepted) {
            return response()->json(['message' => 'offset passt nicht zum bisherigen Upload.', 'received' => $size], 409);
        }

        return response()->json(['received' => $size]);
    }

    public function complete(Request $request, string $version, string $platform): JsonResponse
    {
        $release = $this->draftOrAbort($version, $platform);
        if ($release instanceof JsonResponse) {
            return $release;
        }
        $request->merge(['signature' => is_string($request->input('signature')) ? trim($request->input('signature')) : $request->input('signature')]);
        $data = Validator::make($request->all(), [
            'filename' => ['required', 'string', 'max:200', 'regex:/\A[^\/\\\\\x00-\x1f]+\z/', Rule::notIn(['.', '..'])],
            'size' => ['required', 'integer', 'min:1'],
            'sha256' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'signature' => ['required', 'string', 'max:4096', function (string $attribute, mixed $value, \Closure $fail) {
                if (! is_string($value) || base64_decode($value, true) === false) {
                    $fail('Die Signatur muss der Base64-Inhalt der .sig-Datei sein.');
                }
            }],
        ])->validate();
        [$artifact, $error] = $this->releases->completeUpload(
            $release, $platform, $data['filename'], (int) $data['size'], $data['sha256'], $data['signature'],
        );
        if ($artifact === null) {
            return response()->json(['message' => 'Upload konnte nicht bestätigt werden.', 'error' => $error], 422);
        }

        return response()->json([
            'platform' => $artifact->platform,
            'filename' => $artifact->filename,
            'size' => $artifact->size,
            'sha256' => $artifact->sha256,
        ]);
    }

    public function check(string $platform, string $current): JsonResponse|Response
    {
        $stored = DesktopReleaseService::REQUEST_PLATFORMS[$platform] ?? null;
        abort_if($stored === null, 404);
        if (DesktopReleaseService::parseVersion($current) === null) {
            return response()->json(['message' => 'Ungültige Version.'], 422);
        }
        $update = $this->releases->latestFor($stored, $current);

        return $update === null ? response()->noContent() : response()->json($update);
    }

    private function draftOrAbort(string $version, string $platform): DesktopRelease|JsonResponse
    {
        abort_unless(in_array($platform, DesktopReleaseService::PLATFORMS, true), 404);
        $release = DesktopRelease::query()->where('version', $version)->first();
        abort_if($release === null, 404);
        if (! $release->isDraft()) {
            return response()->json(['message' => 'Nur Entwürfe können neue Dateien erhalten.', 'status' => $release->status], 409);
        }

        return $release;
    }
}
