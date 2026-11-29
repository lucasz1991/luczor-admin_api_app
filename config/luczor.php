<?php

return [
    'memory' => [
        // This secret deliberately has a lifecycle separate from APP_KEY.
        // During rotation, move the old current key to previous_namespace_keys
        // before installing the new key so existing aliases remain addressable.
        'namespace_key' => env('LUCZOR_MEMORY_NAMESPACE_KEY', ''),
        // Durable write tombstones cannot be rekeyed from their request
        // preimage. Keep this independent ledger key stable for their lifetime.
        'ledger_key' => env('LUCZOR_MEMORY_LEDGER_KEY', ''),
        'previous_namespace_keys' => array_values(array_filter(array_map(
            static fn (string $key): string => trim($key),
            explode(',', (string) env('LUCZOR_MEMORY_PREVIOUS_NAMESPACE_KEYS', '')),
        ))),
    ],

    'api_prefix' => env('LUCZOR_API_PREFIX', '/api/v1'),
    'allow_registration' => filter_var(env('LUCZOR_ALLOW_REGISTRATION', true), FILTER_VALIDATE_BOOLEAN),
    'default_model_profile' => env('LUCZOR_DEFAULT_MODEL_PROFILE', 'chat-fast'),
    'proxy' => [
        'connect_timeout' => (int) env('LUCZOR_PROXY_CONNECT_TIMEOUT', 10),
        'timeout' => (int) env('LUCZOR_PROXY_TIMEOUT', 90),
        'max_output_tokens' => (int) env('LUCZOR_PROXY_MAX_OUTPUT_TOKENS', 8192),
        // Anthropic counts adaptive thinking against max_tokens; profile and
        // network policy budgets still apply below this ceiling.
        'anthropic_max_output_tokens' => (int) env('LUCZOR_PROXY_ANTHROPIC_MAX_OUTPUT_TOKENS', 64000),
        'max_input_tokens' => (int) env('LUCZOR_PROXY_MAX_INPUT_TOKENS', 24000),
        'requests_per_minute' => (int) env('LUCZOR_PROXY_REQUESTS_PER_MINUTE', 60),
        'max_request_bytes' => (int) env('LUCZOR_PROXY_MAX_REQUEST_BYTES', 16 * 1024 * 1024),
        'max_response_bytes' => (int) env('LUCZOR_PROXY_MAX_RESPONSE_BYTES', 16 * 1024 * 1024),
        'max_stream_bytes' => (int) env('LUCZOR_PROXY_MAX_STREAM_BYTES', 64 * 1024 * 1024),
        'max_stream_frame_bytes' => (int) env('LUCZOR_PROXY_MAX_STREAM_FRAME_BYTES', 1024 * 1024),
        'circuit_breaker' => [
            'enabled' => filter_var(env('LUCZOR_PROXY_CIRCUIT_BREAKER_ENABLED', true), FILTER_VALIDATE_BOOL),
            'failure_threshold' => max(1, (int) env('LUCZOR_PROXY_CIRCUIT_FAILURE_THRESHOLD', 3)),
            'failure_window_seconds' => max(60, (int) env('LUCZOR_PROXY_CIRCUIT_FAILURE_WINDOW', 300)),
            'cooldown_seconds' => max(1, (int) env('LUCZOR_PROXY_CIRCUIT_COOLDOWN', 60)),
            'max_retry_after_seconds' => max(1, (int) env('LUCZOR_PROXY_CIRCUIT_MAX_RETRY_AFTER', 900)),
            'probe_seconds' => max(1, (int) env('LUCZOR_PROXY_CIRCUIT_PROBE_SECONDS', 15)),
        ],
    ],
    'desktop_releases' => [
        // Signed desktop installers and update bundles; never inside public/ or the git tree.
        'directory' => env('LUCZOR_DESKTOP_RELEASES_DIRECTORY', storage_path('app/private/desktop-releases')),
        'max_chunk_bytes' => (int) env('LUCZOR_DESKTOP_RELEASES_MAX_CHUNK_BYTES', 8 * 1024 * 1024),
        'download_url_ttl_minutes' => (int) env('LUCZOR_DESKTOP_RELEASES_DOWNLOAD_TTL_MINUTES', 120),
    ],
    'device_jobs' => [
        'broadcast_queue' => env('LUCZOR_DEVICE_BROADCAST_QUEUE', 'device-coordination'),
        'private_key' => env('LUCZOR_JOB_PRIVATE_KEY', ''),
        'private_key_file' => env('LUCZOR_JOB_PRIVATE_KEY_FILE', ''),
        'ttl_minutes' => (int) env('LUCZOR_JOB_TTL_MINUTES', 15),
    ],
    'voice' => [
        // Release pipeline value: version + per-platform binary/model URLs and SHA-256 hashes.
        'manifest' => json_decode((string) env('LUCZOR_VOICE_MANIFEST_JSON', '{}'), true) ?: [],
        // Prefer a signed envelope file so manifests do not have to be kept in .env.
        'manifest_file' => env('LUCZOR_VOICE_MANIFEST_FILE', ''),
        'release_root' => storage_path('app/voice/releases'),
    ],
    'realtime' => [
        'public_host' => env('LUCZOR_REVERB_PUBLIC_HOST', parse_url(env('APP_URL', ''), PHP_URL_HOST)),
        'public_port' => (int) env('LUCZOR_REVERB_PUBLIC_PORT', parse_url(env('APP_URL', ''), PHP_URL_PORT) ?: 443),
        'public_scheme' => env('LUCZOR_REVERB_PUBLIC_SCHEME', parse_url(env('APP_URL', ''), PHP_URL_SCHEME) ?: 'https'),
        'allow_internal_http' => env('LUCZOR_ALLOW_INTERNAL_REVERB_HTTP', false),
        'internal_host' => env('LUCZOR_INTERNAL_REVERB_HOST'),
    ],
    'notifications' => [
        'queue' => env('LUCZOR_NOTIFICATION_QUEUE', 'default'),
    ],

    // Cognee memory engine (server-side). Empty base_url => memory disabled,
    // the sync archive still works. See App\Services\LuczorMemoryService.
    'cognee' => [
        'base_url' => env('COGNEE_BASE_URL', ''),
        'api_key' => env('COGNEE_API_KEY', ''),
        // Plesk deployments should keep the service credential in a protected
        // file outside the public web root. When configured, the file is the
        // authoritative source and an unreadable/invalid file fails closed.
        'api_key_file' => env('COGNEE_API_KEY_FILE', ''),
        // Only the bounded /add ingestion and short control-plane calls run
        // in a worker now; LLM-backed cognify is launched asynchronously.
        'timeout' => max(1, (int) env('COGNEE_TIMEOUT', 45)),
        'control_timeout' => max(1, (int) env('COGNEE_CONTROL_TIMEOUT', 8)),
        'ack_timeout' => max(1, (int) env('COGNEE_ACK_TIMEOUT', 3)),
        // Semantic recall is optional and must never inherit the much longer
        // ingestion timeout or multiply it by the number of dataset aliases.
        'semantic_query_timeout' => max(1, (int) env('COGNEE_SEMANTIC_QUERY_TIMEOUT', 3)),
        'content_lock_seconds' => max(90, (int) env('COGNEE_CONTENT_LOCK_SECONDS', 120)),
        // Lost /add responses retain only an encrypted recovery envelope and
        // erase it after this hard upper bound when the source was forgotten.
        'content_snapshot_ttl_seconds' => max(300, (int) env('COGNEE_CONTENT_SNAPSHOT_TTL_SECONDS', 3600)),
        // Cognee 1.4 background improve has no reliable upstream task timeout.
        // Keep it opt-in until the deployment smoke test proves bounded runs.
        'improve_enabled' => filter_var(env('COGNEE_IMPROVE_ENABLED', false), FILTER_VALIDATE_BOOL),
        'improve_min_interval_seconds' => max(300, (int) env('COGNEE_IMPROVE_MIN_INTERVAL_SECONDS', 3600)),
    ],

    // Repository graph policy. The authoritative graph is always local to the
    // desktop; these legacy connector values are ignored by the runtime.
    'graphify' => [
        'mode' => 'local_only',
    ],
];
