<?php

namespace Tests\Feature;

use App\Exceptions\LocalModelManifestConfigurationException;
use App\Models\ApiKey;
use App\Models\User;
use App\Services\LocalModelManifestService;
use App\Services\LocalModelTierService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class LocalModelManifestTest extends TestCase
{
    use RefreshDatabase;

    public function test_desktop_cors_allows_manifest_schema_negotiation(): void
    {
        $origin = 'http://tauri.localhost';
        config()->set('cors.allowed_origins', [$origin]);

        foreach (['/api/v1/bootstrap', '/api/v1/local-model/manifest'] as $route) {
            $preflight = $this->options($route, [], [
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'GET',
                'Access-Control-Request-Headers' => 'x-api-key, x-luczor-local-model-schema',
            ])->assertNoContent()->assertHeader('Access-Control-Allow-Origin', $origin);

            $this->assertStringContainsString(
                'x-luczor-local-model-schema',
                strtolower($preflight->headers->get('Access-Control-Allow-Headers', '')),
            );
        }
    }

    public function test_only_schema_three_and_a_matching_platform_receive_the_verified_projector(): void
    {
        $this->configureFromFixture('explicit_experiment');
        $draft = app(LocalModelTierService::class)->defaults();
        $draft['catalog_version'] = 2026083001;
        $draft['policy_version'] = 2026083001;
        $profile = config('local_models.vision_profiles')['windows-x86_64'][$draft['models'][3]['id']];
        $draft['models'][3]['artifact']['sha256'] = $profile['model_sha256'];
        $draft['models'][3]['runtime']['sha256'] = $profile['runtime_sha256'];
        $draft['models'][3]['runtime']['files'] = array_map(
            static fn (string $name, string $sha256): array => compact('name', 'sha256'),
            array_keys($profile['runtime_files']),
            array_values($profile['runtime_files']),
        );
        $draft['models'][3]['chat_template_hash'] = $profile['chat_template_sha256'];
        $this->configurePayload($draft);
        [, $token] = $this->deviceToken(['settings.read']);
        $legacy = ['X-Api-Key' => $token];
        $vision = $legacy + [LocalModelManifestService::CLIENT_SCHEMA_HEADER => '3'];
        $route = '/api/v1/local-model/manifest?platform=windows-x86_64';

        $this->getJson('/api/v1/bootstrap', $legacy)->assertOk()->assertJsonPath('local_model_manifest.schema_version', 2);
        $this->getJson('/api/v1/bootstrap', $vision)->assertOk()->assertJsonPath('local_model_manifest.schema_version', 3);
        $this->getJson($route, $legacy)->assertOk()->assertJsonPath('payload.schema_version', 2)
            ->assertJsonMissingPath('payload.models.3.vision');
        $this->getJson($route, $vision)->assertOk()->assertJsonPath('payload.schema_version', 3)
            ->assertJsonPath('payload.models.3.vision.projector.sha256', $profile['projector']['sha256'])
            ->assertJsonPath('payload.models.3.vision.projector.size_bytes', 927607584);
        $this->getJson('/api/v1/local-model/manifest?platform=linux-x86_64', $vision)->assertOk()
            ->assertJsonMissingPath('payload.models.3.vision');

        $altered = $draft['models'];
        $altered[3]['runtime']['files'][0]['sha256'] = str_repeat('f', 64);
        config()->set('local_models.models', $altered);
        $this->getJson($route, $vision)->assertOk()->assertJsonMissingPath('payload.models.3.vision');

        $draft['models'][3]['platform_profiles'] = [
            'windows-x86_64' => ['runtime' => $draft['models'][3]['runtime'], 'local_vision_enabled' => false],
        ];
        config()->set('local_models.models', $draft['models']);
        $this->getJson($route, $vision)->assertOk()->assertJsonMissingPath('payload.models.3.vision');

        $draft['models'][3]['platform_profiles']['windows-x86_64'] = [
            'runtime' => array_replace($draft['models'][3]['runtime'], ['sha256' => str_repeat('a', 64)]),
        ];
        config()->set('local_models.models', $draft['models']);
        $this->getJson($route, $vision)->assertOk()->assertJsonMissingPath('payload.models.3.vision');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_metadata_only_contract_keeps_orca_as_default_and_flash_as_explicit_experiment(): void
    {
        $payload = $this->assertManifestCase('metadata_only_default');

        $this->assertSame('orcarouter-qwen3.8-27b-uncensored-q4-k-m', $payload['routing']['default_model_id']);
        $this->assertSame(['qwen3.8-flash-next'], $payload['routing']['experimental_model_ids']);
        $this->assertFalse($payload['models'][0]['enabled']);
        $this->assertNull($payload['models'][0]['artifact']);
    }

    public function test_enabled_unpromoted_flash_is_valid_only_as_an_explicit_experiment(): void
    {
        $payload = $this->assertManifestCase('explicit_experiment');

        $this->assertTrue($payload['models'][0]['enabled']);
        $this->assertFalse($payload['models'][0]['promoted']);
        $this->assertSame('orcarouter-qwen3.8-27b-uncensored-q4-k-m', $payload['routing']['default_model_id']);
        $this->assertTrue($payload['routing']['experimental_opt_in_required']);
    }

    public function test_promoted_flash_becomes_the_default_and_leaves_the_experiment_list(): void
    {
        $payload = $this->assertManifestCase('promoted_preferred');

        $this->assertTrue($payload['models'][0]['promoted']);
        $this->assertSame('stable', $payload['models'][0]['release_channel']);
        $this->assertSame('qwen3.8-flash-next', $payload['routing']['default_model_id']);
        $this->assertSame([], $payload['routing']['experimental_model_ids']);
    }

    public function test_promotion_and_release_channel_change_atomically(): void
    {
        $payload = $this->fixtureCase('explicit_experiment');
        $payload['models'][0]['promoted'] = true;
        $this->configurePayload($payload);
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_promotion_state_invalid');

        $payload = $this->fixtureCase('metadata_only_default');
        $payload['models'][1]['promoted'] = false;
        $this->configurePayload($payload);
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_promotion_state_invalid');
    }

    public function test_php_reproduces_the_cross_layer_golden_envelope_and_tampering_breaks_verification(): void
    {
        $payload = $this->configureFromFixture('explicit_experiment');
        config()->set('local_models.signing.key_id', 'luczor-local-model-test-2026-01');
        config()->set('local_models.signing.private_key', '');
        config()->set(
            'local_models.signing.private_key_file',
            base_path('tests/Fixtures/local-model-manifest-test-private.pem'),
        );
        config()->set(
            'local_models.signing.expected_public_key_sha256',
            $this->fixturePublicKeyFingerprint(),
        );
        [, $token] = $this->deviceToken(['settings.read']);
        $expectedWire = trim((string) file_get_contents(
            base_path('tests/Fixtures/local-model-manifest-golden-envelope.json'),
        ));

        $response = $this->withHeader('X-Api-Key', $token)->getJson('/api/v1/local-model/manifest');
        $response->assertOk();
        $this->assertSame($expectedWire, $response->getContent());
        $envelope = json_decode($expectedWire, true, 512, JSON_THROW_ON_ERROR);
        $canonical = app(LocalModelManifestService::class)->canonicalJson($payload);
        $this->assertSame(
            trim((string) file_get_contents(base_path('tests/Fixtures/local-model-manifest-golden-canonical.json'))),
            $canonical,
        );
        $this->assertSame('1ca6b2f8aedc633ec7f1685d8cc0c89485ffaa2d9e79224e32627d962eba1e0c', hash('sha256', $canonical));

        $publicKey = openssl_pkey_get_public((string) file_get_contents(
            base_path('tests/Fixtures/local-model-manifest-test-public.pem'),
        ));
        $this->assertNotFalse($publicKey);
        $signature = base64_decode($envelope['signature'], true);
        $this->assertIsString($signature);
        $this->assertSame(1, openssl_verify($canonical, $signature, $publicKey, OPENSSL_ALGO_SHA256));

        $tampered = $payload;
        $tampered['models'][0]['enabled'] = false;
        $this->assertSame(0, openssl_verify(
            app(LocalModelManifestService::class)->canonicalJson($tampered),
            $signature,
            $publicKey,
            OPENSSL_ALGO_SHA256,
        ));
    }

    public function test_manifest_requires_settings_read_and_fails_safely_without_a_signing_key(): void
    {
        [, $wrongAbility] = $this->deviceToken(['sync.read']);
        $this->withHeader('X-Api-Key', $wrongAbility)
            ->getJson('/api/v1/local-model/manifest')
            ->assertForbidden();

        [, $token] = $this->deviceToken(['settings.read']);
        config()->set('local_models.signing.private_key', '');
        config()->set('local_models.signing.private_key_file', '');

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('code', 'local_model_signing_key_invalid')
            ->assertJsonMissingPath('exception');
    }

    public function test_bootstrap_discovers_the_manifest_and_separates_local_from_external_routing(): void
    {
        $this->configureFromFixture('metadata_only_default');
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)->getJson('/api/v1/bootstrap')
            ->assertOk()
            ->assertJsonPath('local_model_manifest.url', '/api/v1/local-model/manifest')
            ->assertJsonPath('local_model_manifest.schema_version', 1)
            ->assertJsonPath('local_model_manifest.catalog_version', 2026083001)
            ->assertJsonPath('local_model_manifest.policy_version', 2026083001)
            ->assertJsonPath('local_model_manifest.key_id', 'test-local-model-key')
            ->assertJsonPath('local_model_manifest.available', true)
            ->assertJsonPath('routing.legacy_scope', 'external_provider')
            ->assertJsonPath('routing.external_routing_managed_by', 'server')
            ->assertJsonPath('routing.external_client_model_selection', false)
            ->assertJsonPath('routing.local_routing_managed_by', 'desktop_signed_policy')
            ->assertJsonPath('routing.local_model_manifest_required', true);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_open_basedir_signing_key_warnings_keep_bootstrap_available_and_manifest_unavailable(): void
    {
        $this->configureFromFixture('metadata_only_default');
        $keyPath = dirname(base_path());
        config()->set('local_models.signing.private_key', '');
        config()->set('local_models.signing.private_key_file', $keyPath);
        [, $token] = $this->deviceToken(['settings.read']);
        $this->assertNotFalse(ini_set('open_basedir', base_path().PATH_SEPARATOR.sys_get_temp_dir()));

        $warnings = [];
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): never {
            $warnings[] = $message;
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $this->assertUnavailableSigningFile($token, $keyPath);
            $this->app->detectEnvironment(fn () => 'production');
            $this->assertUnavailableSigningFile($token, $keyPath);
        } finally {
            restore_error_handler();
            $this->app->detectEnvironment(fn () => 'testing');
        }
        $this->assertTrue((bool) array_filter($warnings, fn (string $warning) => str_starts_with($warning, 'is_readable(')));
        $this->assertTrue((bool) array_filter($warnings, fn (string $warning) => str_starts_with($warning, 'realpath(')));
    }

    public function test_signing_file_read_warning_does_not_escape_as_an_http_500_or_raw_exception(): void
    {
        $this->configureFromFixture('metadata_only_default');
        $keyPath = base_path('tests/Fixtures');
        config()->set('local_models.signing.private_key', '');
        config()->set('local_models.signing.private_key_file', $keyPath);
        [, $token] = $this->deviceToken(['settings.read']);
        $warnings = [];
        set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$warnings): never {
            $warnings[] = $message;
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $this->assertUnavailableSigningFile($token, $keyPath);
        } finally {
            restore_error_handler();
        }
        $this->assertTrue((bool) array_filter($warnings, fn (string $warning) => str_starts_with($warning, 'file_get_contents(')));
    }

    private function assertUnavailableSigningFile(string $token, string $keyPath): void
    {
        $service = app(LocalModelManifestService::class);
        $this->assertFalse($service->discovery()['available']);
        $bootstrap = $this->withHeader('X-Api-Key', $token)->getJson('/api/v1/bootstrap');
        $bootstrap->assertOk()->assertJsonPath('local_model_manifest.available', false);
        $response = $this->withHeader('X-Api-Key', $token)->getJson('/api/v1/local-model/manifest');
        $response->assertStatus(503)
            ->assertJsonPath('code', 'local_model_signing_key_unreadable')
            ->assertJsonMissingPath('exception');
        $this->assertStringNotContainsString($keyPath, $bootstrap->getContent());
        $this->assertStringNotContainsString($keyPath, $response->getContent());
        try {
            $service->envelope();
            $this->fail('An unreadable signing key must be rejected.');
        } catch (LocalModelManifestConfigurationException $exception) {
            $this->assertSame('local_model_signing_key_unreadable', $exception->reasonCode);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString($keyPath, $exception->getMessage());
        }
    }

    public function test_enabled_model_with_incomplete_artifact_metadata_is_rejected(): void
    {
        $payload = $this->fixtureCase('metadata_only_default');
        $payload['models'][0]['enabled'] = true;
        $this->configurePayload($payload);
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_enabled_metadata_incomplete');
    }

    public function test_enabled_model_requires_a_signed_positive_vram_threshold(): void
    {
        $payload = $this->fixtureCase('explicit_experiment');
        $payload['models'][0]['capacity_policy']['min_vram_bytes'] = null;
        $this->configurePayload($payload);
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_enabled_metadata_incomplete');
    }

    public function test_v1_catalog_rejects_missing_extra_and_alternative_release_ids(): void
    {
        $base = $this->fixtureCase('metadata_only_default');
        $cases = [];

        $missing = $base;
        array_pop($missing['models']);
        $cases[] = [$missing, 'local_model_catalog_invalid'];

        $extra = $base;
        $third = $extra['models'][1];
        $third['id'] = 'third-local-model';
        $extra['models'][] = $third;
        $cases[] = [$extra, 'local_model_catalog_invalid'];

        $alternative = $base;
        $alternative['models'][1]['id'] = 'alternative-local-model';
        $cases[] = [$alternative, 'local_model_catalog_unsupported'];

        [, $token] = $this->deviceToken(['settings.read']);
        foreach ($cases as [$payload, $expectedCode]) {
            $this->configurePayload($payload);
            $this->withHeader('X-Api-Key', $token)
                ->getJson('/api/v1/local-model/manifest')
                ->assertStatus(503)
                ->assertJsonPath('code', $expectedCode);
        }
    }

    public function test_v1_model_roles_are_bound_to_the_exact_release_ids(): void
    {
        foreach ([[0, 'fallback'], [1, 'preferred']] as [$index, $role]) {
            $payload = $this->fixtureCase('metadata_only_default');
            $payload['models'][$index]['routing_role'] = $role;
            $this->configurePayload($payload);
            [, $token] = $this->deviceToken(['settings.read']);

            $this->withHeader('X-Api-Key', $token)
                ->getJson('/api/v1/local-model/manifest')
                ->assertStatus(503)
                ->assertJsonPath('code', 'local_model_routing_role_invalid');
        }
    }

    public function test_orca_fallback_remains_stable_and_promoted_when_flash_is_promoted(): void
    {
        $payload = $this->fixtureCase('promoted_preferred');
        $payload['models'][1]['promoted'] = false;
        $payload['models'][1]['release_channel'] = 'experimental';
        $this->configurePayload($payload);
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_fallback_state_invalid');
    }

    public function test_health_cooldown_is_at_least_one_second(): void
    {
        $payload = $this->fixtureCase('metadata_only_default');
        $payload['models'][0]['health_policy']['cooldown_ms'] = 999;
        $this->configurePayload($payload);
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_health_policy_invalid');
    }

    public function test_configured_public_key_pin_must_match_the_signing_key(): void
    {
        $this->configureFromFixture('metadata_only_default');
        config()->set('local_models.signing.expected_public_key_sha256', str_repeat('0', 64));
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_signing_public_key_mismatch');
    }

    public function test_production_signing_key_must_be_absolute_and_outside_the_checkout(): void
    {
        $this->configureFromFixture('metadata_only_default');
        config()->set('local_models.signing.private_key', '');
        config()->set(
            'local_models.signing.private_key_file',
            base_path('tests/Fixtures/local-model-manifest-test-private.pem'),
        );
        config()->set(
            'local_models.signing.expected_public_key_sha256',
            $this->fixturePublicKeyFingerprint(),
        );

        try {
            app(LocalModelManifestService::class)->envelope(true);
            $this->fail('A production signing key inside the checkout must be rejected.');
        } catch (LocalModelManifestConfigurationException $exception) {
            $this->assertSame('local_model_signing_key_path_unsafe', $exception->reasonCode);
        }

        config()->set('local_models.signing.private_key_file', 'tests/Fixtures/local-model-manifest-test-private.pem');
        try {
            app(LocalModelManifestService::class)->envelope(true);
            $this->fail('A relative production signing-key path must be rejected.');
        } catch (LocalModelManifestConfigurationException $exception) {
            $this->assertSame('local_model_signing_key_path_unsafe', $exception->reasonCode);
        }
    }

    public function test_production_signing_requires_the_expected_public_key_pin(): void
    {
        $this->configureFromFixture('metadata_only_default');
        $externalPrivateKey = tempnam(sys_get_temp_dir(), 'luczor-local-model-key-');
        $this->assertIsString($externalPrivateKey);
        $this->assertTrue(copy(
            base_path('tests/Fixtures/local-model-manifest-test-private.pem'),
            $externalPrivateKey,
        ));

        try {
            config()->set('local_models.signing.private_key', '');
            config()->set('local_models.signing.private_key_file', $externalPrivateKey);
            config()->set('local_models.signing.expected_public_key_sha256', '');

            app(LocalModelManifestService::class)->envelope(true);
            $this->fail('A production signing key without a public-key pin must be rejected.');
        } catch (LocalModelManifestConfigurationException $exception) {
            $this->assertSame('local_model_signing_public_key_pin_missing', $exception->reasonCode);
        } finally {
            @unlink($externalPrivateKey);
        }
    }

    public function test_fractional_benchmark_numbers_are_rejected_to_keep_canonical_bytes_cross_language_safe(): void
    {
        $payload = $this->fixtureCase('explicit_experiment');
        $payload['models'][0]['capacity_policy']['benchmark_thresholds']['min_decode_tokens_per_second'] = 5.5;
        $this->configurePayload($payload);
        [, $token] = $this->deviceToken(['settings.read']);

        $this->withHeader('X-Api-Key', $token)
            ->getJson('/api/v1/local-model/manifest')
            ->assertStatus(503)
            ->assertJsonPath('code', 'local_model_benchmark_policy_invalid');
    }

    public function test_gpu_backend_and_runtime_library_pins_are_preserved_and_signed(): void
    {
        $payload = $this->fixtureCase('explicit_experiment');
        $payload['models'][0]['runtime']['backend'] = 'cuda';
        $payload['models'][0]['runtime']['files'] = [['name' => 'ggml-cuda.dll', 'sha256' => str_repeat('a', 64)]];
        $this->configurePayload($payload);
        $service = app(LocalModelManifestService::class);
        $envelope = $service->envelope();
        $this->assertSame($payload['models'][0]['runtime'], $envelope['payload']['models'][0]['runtime']);
        $publicKey = openssl_pkey_get_public((string) config('local_models.testing_public_key'));
        $signature = base64_decode($envelope['signature'], true);
        $this->assertSame(1, openssl_verify($service->canonicalJson($envelope['payload']), $signature, $publicKey, OPENSSL_ALGO_SHA256));
        $tampered = $envelope['payload'];
        $tampered['models'][0]['runtime']['files'][0]['sha256'] = str_repeat('b', 64);
        $this->assertSame(0, openssl_verify($service->canonicalJson($tampered), $signature, $publicKey, OPENSSL_ALGO_SHA256));
        $this->assertArrayNotHasKey('backend', $envelope['payload']['models'][1]['runtime']);
        $this->assertArrayNotHasKey('files', $envelope['payload']['models'][1]['runtime']);
    }

    public function test_runtime_extension_rejects_untrusted_library_paths_duplicates_and_unknown_backends(): void
    {
        $baseline = $this->fixtureCase('explicit_experiment');
        $this->configurePayload($baseline);
        $files = fn (string $name): array => [['name' => $name, 'sha256' => str_repeat('a', 64)]];
        $invalid = [
            ['backend' => 'unchecked'], ['backend' => null],
            ['files' => $files('../ggml-cuda.dll')], ['files' => $files('C:\\ggml-cuda.dll')],
            ['files' => $files('ggml-cuda.exe')], ['files' => $files('ggml-cuda.dll:stream')],
            ['files' => array_merge($files('ggml-cuda.dll'), $files('GGML-CUDA.DLL'))],
            ['files' => [['name' => 'ggml-cuda.dll', 'sha256' => 'invalid']]],
            ['files' => ['name' => 'ggml-cuda.dll']], ['files' => array_fill(0, 129, $files('ggml-cuda.dll')[0])],
        ];
        foreach ($invalid as $extension) {
            $catalog = $baseline;
            $catalog['models'][0]['runtime'] = array_merge($catalog['models'][0]['runtime'], $extension);
            try {
                app(LocalModelManifestService::class)->validateCatalog($catalog);
                $this->fail('An invalid runtime extension must not be signed.');
            } catch (LocalModelManifestConfigurationException $exception) {
                $this->assertStringStartsWith('local_model_runtime_', $exception->reasonCode);
            }
        }
    }

    public function test_enabled_model_context_must_be_inside_its_runtime_range(): void
    {
        $baseline = $this->fixtureCase('explicit_experiment');
        foreach ([
            $baseline['models'][0]['runtime']['min_context_tokens'] - 1,
            $baseline['models'][0]['runtime']['max_context_tokens'] + 1,
        ] as $contextLimit) {
            $catalog = $baseline;
            $catalog['models'][0]['context_limit'] = $contextLimit;
            try {
                app(LocalModelManifestService::class)->validateCatalog($catalog);
                $this->fail('An enabled model must use a context supported by its signed runtime.');
            } catch (LocalModelManifestConfigurationException $exception) {
                $this->assertSame('local_model_context_outside_runtime_range', $exception->reasonCode);
            }
        }
    }

    public function test_accelerator_memory_scope_is_optional_and_covered_by_the_signature(): void
    {
        $payload = $this->fixtureCase('explicit_experiment');
        $payload['models'][0]['capacity_policy']['accelerator_memory_scope'] = 'compatible_group';
        $this->configurePayload($payload);
        $service = app(LocalModelManifestService::class);
        $envelope = $service->envelope();
        $this->assertSame($payload['models'][0]['capacity_policy'], $envelope['payload']['models'][0]['capacity_policy']);
        $this->assertArrayNotHasKey('accelerator_memory_scope', $envelope['payload']['models'][1]['capacity_policy']);

        $publicKey = openssl_pkey_get_public((string) config('local_models.testing_public_key'));
        $signature = base64_decode($envelope['signature'], true);
        $this->assertSame(1, openssl_verify($service->canonicalJson($envelope['payload']), $signature, $publicKey, OPENSSL_ALGO_SHA256));
        $tampered = $envelope['payload'];
        $tampered['models'][0]['capacity_policy']['accelerator_memory_scope'] = 'single_device';
        $this->assertSame(0, openssl_verify($service->canonicalJson($tampered), $signature, $publicKey, OPENSSL_ALGO_SHA256));
        $this->assertSame('single_device', $service->validateCatalog($tampered)['models'][0]['capacity_policy']['accelerator_memory_scope']);
    }

    public function test_accelerator_memory_scope_rejects_explicit_null_unknown_values_and_wrong_types(): void
    {
        $baseline = $this->fixtureCase('explicit_experiment');
        $this->configurePayload($baseline);
        foreach ([null, '', 'all', 'single-device', 'COMPATIBLE_GROUP', false, 1, ['compatible_group']] as $scope) {
            $catalog = $baseline;
            $catalog['models'][0]['capacity_policy']['accelerator_memory_scope'] = $scope;
            try {
                app(LocalModelManifestService::class)->validateCatalog($catalog);
                $this->fail('An invalid accelerator memory scope must not enter the signed catalog.');
            } catch (LocalModelManifestConfigurationException $exception) {
                $this->assertSame('local_model_accelerator_memory_scope_invalid', $exception->reasonCode);
            }
        }
    }

    /** @return array<string,mixed> */
    private function assertManifestCase(string $case): array
    {
        $expected = $this->configureFromFixture($case);
        [, $token] = $this->deviceToken(['settings.read']);
        $response = $this->withHeader('X-Api-Key', $token)->getJson('/api/v1/local-model/manifest');

        $response->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $envelope = $response->json();
        $this->assertSame(
            ['key_id', 'algorithm', 'payload_sha256', 'payload', 'signature'],
            array_keys($envelope),
        );
        $this->assertSame('test-local-model-key', $envelope['key_id']);
        $this->assertSame('RSA-SHA256', $envelope['algorithm']);
        $this->assertSame($expected, $envelope['payload']);

        $canonical = app(LocalModelManifestService::class)->canonicalJson($envelope['payload']);
        $this->assertSame(hash('sha256', $canonical), $envelope['payload_sha256']);
        $signature = base64_decode($envelope['signature'], true);
        $this->assertIsString($signature);
        $publicKey = openssl_pkey_get_public((string) config('local_models.testing_public_key'));
        $this->assertNotFalse($publicKey);
        $this->assertSame(1, openssl_verify($canonical, $signature, $publicKey, OPENSSL_ALGO_SHA256));

        return $envelope['payload'];
    }

    /** @return array<string,mixed> */
    private function configureFromFixture(string $case): array
    {
        $payload = $this->fixtureCase($case);
        $this->configurePayload($payload);

        return $payload;
    }

    /** @param array<string,mixed> $payload */
    private function configurePayload(array $payload): void
    {
        Carbon::setTestNow('2026-08-30T12:00:00Z');
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $this->assertNotFalse($key);
        $this->assertTrue(openssl_pkey_export($key, $privateKey));
        $details = openssl_pkey_get_details($key);
        $this->assertIsArray($details);

        config()->set('local_models.schema_version', $payload['schema_version']);
        config()->set('local_models.catalog_version', $payload['catalog_version']);
        config()->set('local_models.policy_version', $payload['policy_version']);
        config()->set('local_models.ttl_seconds', 3600);
        config()->set('local_models.catalog_override_valid', true);
        config()->set('local_models.models', $payload['models']);
        config()->set('local_models.routing', $payload['routing']);
        config()->set('local_models.signing.key_id', 'test-local-model-key');
        config()->set('local_models.signing.private_key', $privateKey);
        config()->set('local_models.signing.private_key_file', '');
        config()->set('local_models.signing.expected_public_key_sha256', '');
        config()->set('local_models.testing_public_key', $details['key']);
    }

    /** @return array<string,mixed> */
    private function fixtureCase(string $case): array
    {
        $fixture = json_decode(
            (string) file_get_contents(base_path('tests/Fixtures/local-model-manifest-v1.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return $fixture['cases'][$case];
    }

    private function fixturePublicKeyFingerprint(): string
    {
        $publicKey = openssl_pkey_get_public((string) file_get_contents(
            base_path('tests/Fixtures/local-model-manifest-test-public.pem'),
        ));
        $this->assertNotFalse($publicKey);
        $details = openssl_pkey_get_details($publicKey);
        $this->assertIsArray($details);

        return hash('sha256', $details['key']);
    }

    /** @param array<int,string> $abilities
     * @return array{0:User,1:string}
     */
    private function deviceToken(array $abilities): array
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'role' => 'user']);
        $minted = ApiKey::mint([
            'user_id' => $user->id,
            'name' => 'Desktop',
            'abilities' => $abilities,
            'active' => true,
        ]);

        return [$user, $minted['plain']];
    }
}
