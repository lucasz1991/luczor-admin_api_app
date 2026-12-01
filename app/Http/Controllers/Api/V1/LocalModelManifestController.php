<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\LocalModelManifestConfigurationException;
use App\Http\Controllers\Controller;
use App\Services\LocalModelManifestService;
use App\Services\LocalModelPlatformProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class LocalModelManifestController extends Controller
{
    public function signingKey(LocalModelManifestService $manifest): JsonResponse
    {
        try {
            return response()->json($manifest->publicSigningKey())
                ->header('Cache-Control', 'no-store')
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (LocalModelManifestConfigurationException $exception) {
            return response()->json([
                'message' => 'Local-model signing key is currently unavailable.',
                'code' => $exception->reasonCode,
            ], 503)->header('Cache-Control', 'no-store');
        }
    }

    public function __invoke(LocalModelManifestService $manifest, Request $request): JsonResponse
    {
        $input = $request->validate(['platform' => ['sometimes', 'string', Rule::in(LocalModelPlatformProfile::TARGETS)]]);
        try {
            $manifest = $manifest->forClientSchema($request->header(LocalModelManifestService::CLIENT_SCHEMA_HEADER));
            if (isset($input['platform'])) {
                $manifest = $manifest->forPlatform($input['platform']);
            }

            return response()->json(
                $manifest->envelope(),
                200,
                [],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
            )
                ->header('Cache-Control', 'private, no-store')
                ->header('Vary', LocalModelManifestService::CLIENT_SCHEMA_HEADER)
                ->header('X-Content-Type-Options', 'nosniff');
        } catch (LocalModelManifestConfigurationException $exception) {
            return response()->json([
                'message' => 'Local-model policy is currently unavailable.',
                'code' => $exception->reasonCode,
            ], 503)->header('Cache-Control', 'no-store');
        }
    }
}
