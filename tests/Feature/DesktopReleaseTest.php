<?php

namespace Tests\Feature;

use App\Events\DesktopReleasePublished;
use App\Models\ApiKey;
use App\Models\DesktopRelease;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class DesktopReleaseTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $releaseKey;

    private string $deviceKey;

    private const SIGNATURE = 'dW50cnVzdGVkIGNvbW1lbnQ6IHNpZ25hdHVyZSBmcm9tIHRhdXJpIHNlY3JldCBrZXkK';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/luczor-desktop-releases-'.bin2hex(random_bytes(8));
        config([
            'luczor.desktop_releases.directory' => $this->root,
            'luczor.desktop_releases.max_chunk_bytes' => 16,
        ]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->releaseKey = ApiKey::mint(['user_id' => $admin->id, 'name' => 'Release CI', 'abilities' => ['desktop.releases.write'], 'active' => true])['plain'];
        $user = User::factory()->create();
        $this->deviceKey = ApiKey::mint(['user_id' => $user->id, 'name' => 'Device', 'abilities' => ApiKey::DEVICE_ABILITIES, 'active' => true])['plain'];
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function asRelease(): self
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->releaseKey);
    }

    private function putChunk(string $version, string $platform, int $offset, string $bytes, ?string $key = null): TestResponse
    {
        return $this->call(
            'PUT',
            "/api/v1/desktop-releases/{$version}/artifacts/{$platform}?offset={$offset}",
            [], [], [],
            ['HTTP_AUTHORIZATION' => 'Bearer '.($key ?? $this->releaseKey), 'CONTENT_TYPE' => 'application/octet-stream', 'HTTP_ACCEPT' => 'application/json'],
            $bytes,
        );
    }

    /** Uploads $bytes in 16-byte chunks and completes the artifact. */
    private function upload(string $version, string $platform, string $bytes, string $filename = 'Luczor_setup.exe'): TestResponse
    {
        foreach (str_split($bytes, 16) as $index => $chunk) {
            $this->putChunk($version, $platform, $index * 16, $chunk)->assertOk();
        }

        return $this->asRelease()->postJson("/api/v1/desktop-releases/{$version}/artifacts/{$platform}/complete", [
            'filename' => $filename,
            'size' => strlen($bytes),
            'sha256' => hash('sha256', $bytes),
            'signature' => '  '.self::SIGNATURE."\n",
        ]);
    }

    private function publishedRelease(string $version, array $files, string $mode = 'offer'): DesktopRelease
    {
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => $version, 'notes' => 'Hinweis '.$version])->assertSuccessful();
        foreach ($files as $platform => $bytes) {
            $this->upload($version, $platform, $bytes)->assertOk();
        }
        $release = DesktopRelease::query()->where('version', $version)->firstOrFail();
        $release->forceFill(['status' => 'published', 'mode' => $mode, 'published_at' => now()])->save();

        return $release;
    }

    private function check(string $platform, string $current): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->deviceKey)->getJson("/api/v1/desktop/update/{$platform}/{$current}");
    }

    public function test_upload_routes_require_the_release_ability(): void
    {
        $this->withHeader('Authorization', 'Bearer '.$this->deviceKey)
            ->postJson('/api/v1/desktop-releases', ['version' => '2.9.4'])->assertForbidden();
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => '2.9.4'])->assertCreated();
        $this->putChunk('2.9.4', 'linux-x86_64-deb', 0, 'abc', $this->deviceKey)->assertForbidden();
        $this->withHeader('Authorization', 'Bearer '.$this->deviceKey)
            ->postJson('/api/v1/desktop-releases/2.9.4/artifacts/linux-x86_64-deb/complete', [])->assertForbidden();
        $this->assertNotContains('desktop.releases.write', ApiKey::DEVICE_ABILITIES);
    }

    public function test_draft_creation_is_idempotent_and_rejects_published_or_invalid_versions(): void
    {
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => '2.9.4', 'notes' => 'a'])
            ->assertCreated()->assertJson(['version' => '2.9.4', 'status' => 'draft', 'mode' => 'offer']);
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => '2.9.4', 'notes' => 'b'])
            ->assertOk()->assertJson(['version' => '2.9.4', 'status' => 'draft']);
        $this->assertSame('b', DesktopRelease::query()->value('notes'));
        DesktopRelease::query()->update(['status' => 'published']);
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => '2.9.4'])->assertStatus(409);
        foreach (['2.9', 'v2.9.4', '2.9.4-beta', '02.9.4'] as $invalid) {
            $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => $invalid])->assertStatus(422);
        }
    }

    public function test_chunked_upload_checks_offsets_size_and_hash(): void
    {
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => '2.9.4'])->assertCreated();
        $this->putChunk('2.9.4', 'linux-x86_64-deb', 0, 'first-chunk')->assertOk()->assertJson(['received' => 11]);
        $this->putChunk('2.9.4', 'linux-x86_64-deb', 5, 'x')->assertStatus(409)->assertJson(['received' => 11]);
        $this->putChunk('2.9.4', 'linux-x86_64-deb', 11, str_repeat('y', 17))->assertStatus(413);
        $this->putChunk('2.9.4', 'linux-x86_64-deb', 11, '-second')->assertOk()->assertJson(['received' => 18]);
        $this->putChunk('2.9.4', 'linux-x86_64-deb', 0, 'restart')->assertOk()->assertJson(['received' => 7]);
        $this->putChunk('2.9.4', 'unknown-platform', 0, 'x')->assertNotFound();
        $this->putChunk('9.9.9', 'linux-x86_64-deb', 0, 'x')->assertNotFound();

        $complete = fn (array $override) => $this->asRelease()->postJson('/api/v1/desktop-releases/2.9.4/artifacts/linux-x86_64-deb/complete', array_merge([
            'filename' => 'Luczor_2.9.4_amd64.deb', 'size' => 7, 'sha256' => hash('sha256', 'restart'), 'signature' => self::SIGNATURE,
        ], $override));
        $complete(['sha256' => hash('sha256', 'other')])->assertStatus(422);
        $complete(['size' => 8])->assertStatus(422);
        $complete(['filename' => '../evil.deb'])->assertStatus(422);
        $complete(['signature' => 'not base64 !!'])->assertStatus(422);
        $this->assertDatabaseCount('desktop_release_artifacts', 0);
        $complete([])->assertOk()->assertJson(['platform' => 'linux-x86_64-deb', 'size' => 7, 'sha256' => hash('sha256', 'restart')]);
        $this->assertSame('restart', file_get_contents($this->root.'/'.hash('sha256', 'restart')));
        $this->assertSame(self::SIGNATURE, DesktopRelease::query()->first()->artifacts()->value('signature'));
        $this->assertFileDoesNotExist($this->root.'/uploads/'.DesktopRelease::query()->value('id').'-linux-x86_64-deb.part');

        // Replacing the artifact removes the now unreferenced old file.
        $this->upload('2.9.4', 'linux-x86_64-deb', 'replacement')->assertOk();
        $this->assertFileDoesNotExist($this->root.'/'.hash('sha256', 'restart'));
        $this->assertDatabaseCount('desktop_release_artifacts', 1);
    }

    public function test_non_draft_releases_reject_uploads(): void
    {
        $this->publishedRelease('2.9.4', ['linux-x86_64-deb' => 'package']);
        $this->putChunk('2.9.4', 'linux-x86_64-deb', 0, 'x')->assertStatus(409);
        $this->asRelease()->postJson('/api/v1/desktop-releases/2.9.4/artifacts/linux-x86_64-deb/complete', [
            'filename' => 'a.deb', 'size' => 1, 'sha256' => str_repeat('a', 64), 'signature' => self::SIGNATURE,
        ])->assertStatus(409);
    }

    public function test_check_offers_only_newer_published_versions_compared_numerically(): void
    {
        $this->check('linux-x86_64-deb', '2.9.3')->assertNoContent();
        $this->publishedRelease('2.9.10', ['linux-x86_64-deb' => 'nine-ten'], 'auto');
        $this->publishedRelease('2.10.0', ['windows-x86_64-nsis' => 'windows-only']);
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => '3.0.0'])->assertCreated();
        $this->upload('3.0.0', 'linux-x86_64-deb', 'draft-bytes')->assertOk();
        $withdrawn = $this->publishedRelease('2.11.0', ['linux-x86_64-deb' => 'withdrawn-bytes']);
        $withdrawn->forceFill(['status' => 'withdrawn', 'withdrawn_at' => now()])->save();

        $response = $this->check('linux-x86_64-deb', '2.9.3')->assertOk()
            ->assertJson(['version' => '2.9.10', 'notes' => 'Hinweis 2.9.10', 'signature' => self::SIGNATURE, 'mode' => 'auto']);
        $this->assertEqualsCanonicalizing(['version', 'notes', 'pub_date', 'url', 'signature', 'mode'], array_keys($response->json()));
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, $response->json('pub_date')));
        $this->assertStringContainsString('/api/v1/desktop/update/download/'.hash('sha256', 'nine-ten'), $response->json('url'));
        $this->check('linux-x86_64-deb', '2.9.10')->assertNoContent();
        $this->check('windows-x86_64-nsis', '2.9.10')->assertOk()->assertJson(['version' => '2.10.0']);
        $this->check('windows-x86_64-nsis', '2.10.0')->assertNoContent();
        $this->check('linux-x86_64-rpm', '2.9.3')->assertNotFound();
        $this->check('linux-x86_64-deb', 'latest')->assertStatus(422);
        $this->flushHeaders()->getJson('/api/v1/desktop/update/linux-x86_64-deb/2.9.3')->assertUnauthorized();
    }

    public function test_each_mac_architecture_receives_only_its_own_bundle(): void
    {
        $this->publishedRelease('2.9.4', ['darwin-aarch64-app' => 'apple-silicon-bundle']);
        $this->check('darwin-aarch64-app', '2.9.3')->assertOk()->assertJson(['version' => '2.9.4']);
        // An Intel Mac must never receive an Apple Silicon bundle.
        $this->check('darwin-x86_64-app', '2.9.3')->assertNoContent();
        $this->check('darwin-universal-app', '2.9.3')->assertNotFound();
    }

    public function test_download_requires_a_valid_signature_and_a_published_release(): void
    {
        $release = $this->publishedRelease('2.9.4', ['windows-x86_64-nsis' => 'installer-bytes']);
        $url = $this->check('windows-x86_64-nsis', '2.9.3')->json('url');
        $path = parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        $download = $this->get($path)->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
        $this->assertSame('installer-bytes', $download->streamedContent() ?: file_get_contents($download->baseResponse->getFile()->getPathname()));
        $this->assertStringContainsString('Luczor_setup.exe', (string) $download->headers->get('Content-Disposition'));
        $this->get(str_replace('signature=', 'signature=0', $path))->assertForbidden();
        $this->get(parse_url($url, PHP_URL_PATH))->assertForbidden();

        $release->forceFill(['status' => 'withdrawn'])->save();
        $this->get($path)->assertNotFound();
    }

    public function test_admin_publishes_drafts_with_artifacts_and_broadcasts_once(): void
    {
        Event::fake([DesktopReleasePublished::class]);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->asRelease()->postJson('/api/v1/desktop-releases', ['version' => '2.9.4'])->assertCreated();
        $release = DesktopRelease::query()->firstOrFail();

        $this->actingAs($admin)->post(route('admin.desktop-releases.publish', $release), ['mode' => 'auto', 'notes' => 'x'])
            ->assertSessionHasErrors('release');
        $this->assertSame('draft', $release->fresh()->status);
        Event::assertNotDispatched(DesktopReleasePublished::class);

        $this->upload('2.9.4', 'windows-x86_64-nsis', 'installer')->assertOk();
        $this->actingAs($admin)->post(route('admin.desktop-releases.publish', $release), ['mode' => 'auto', 'notes' => 'Neu'])
            ->assertSessionHasNoErrors();
        $fresh = $release->fresh();
        $this->assertSame(['published', 'auto', 'Neu', $admin->id], [$fresh->status, $fresh->mode, $fresh->notes, $fresh->published_by]);
        Event::assertDispatchedTimes(DesktopReleasePublished::class, 1);
        Event::assertDispatched(DesktopReleasePublished::class, fn ($event) => $event->version === '2.9.4' && $event->mode === 'auto'
            && $event->broadcastAs() === 'desktop.release.published' && $event->broadcastWith() === ['version' => '2.9.4', 'mode' => 'auto']);

        $this->actingAs($admin)->patch(route('admin.desktop-releases.update', $release), ['mode' => 'offer', 'notes' => 'Geändert'])
            ->assertSessionHasNoErrors();
        $this->assertSame('offer', $release->fresh()->mode);
        $this->actingAs($admin)->post(route('admin.desktop-releases.withdraw', $release))->assertSessionHasNoErrors();
        $this->assertSame('withdrawn', $release->fresh()->status);
        $this->actingAs($admin)->post(route('admin.desktop-releases.publish', $release), ['mode' => 'offer'])->assertSessionHasErrors('release');
        $this->assertSame('withdrawn', $release->fresh()->status);
        Event::assertDispatchedTimes(DesktopReleasePublished::class, 1);
    }

    public function test_broadcast_targets_every_active_device(): void
    {
        $user = User::factory()->create();
        Device::query()->create(['user_id' => $user->id, 'device_id' => 'active-device', 'name' => 'A', 'status' => 'online']);
        Device::query()->create(['user_id' => $user->id, 'device_id' => 'revoked-device', 'name' => 'B', 'status' => 'online', 'revoked_at' => now()]);
        $channels = array_map(fn ($channel) => $channel->name, (new DesktopReleasePublished('2.9.4', 'offer'))->broadcastOn());
        $this->assertSame(['private-device.active-device'], $channels);
    }

    public function test_admin_page_is_admin_only(): void
    {
        $this->publishedRelease('2.9.4', ['linux-x86_64-deb' => 'package']);
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get(route('admin.desktop-releases'))
            ->assertOk()->assertSee('Version 2.9.4')->assertSee('desktop.releases.write')->assertSee('fehlt');
    }

    public function test_admin_page_is_forbidden_for_other_users(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']))->get(route('admin.desktop-releases'))->assertForbidden();
        $release = DesktopRelease::query()->create(['version' => '2.9.4', 'status' => 'draft', 'mode' => 'offer']);
        $this->post(route('admin.desktop-releases.publish', $release), ['mode' => 'auto'])->assertForbidden();
        $this->assertSame('draft', $release->fresh()->status);
    }
}
