<?php

namespace Tests\Feature;

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Services\CameraEvents\Images\CameraEventImageStore;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DahuaWebhookTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<mixed> */
    private array $snapshotResponses = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(function () {
            return array_shift($this->snapshotResponses)
                ?? Http::response(file_get_contents(base_path('tests/Fixtures/scene.jpg')), 200, ['Content-Type' => 'image/jpeg']);
        });
    }

    public function test_active_camera_can_send_authenticated_ivs_webhook(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        $camera = Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        $camera->rules()->create([
            'code' => 'perimeter',
            'title' => 'Пересечение линии',
        ]);

        Queue::fake();
        Log::spy();

        $response = $this->withBasicAuth($username, $password)->get($url);

        $response->assertOk();
        $response->assertContent('OK');
        $response->assertHeader(
            'Content-Type',
            'text/plain; charset=utf-8',
        );

        $this->assertDatabaseCount('camera_events', 1);

        $cameraEvent = CameraEvent::query()->firstOrFail();

        $this->assertDatabaseHas('camera_events', [
            'id' => $cameraEvent->id,
            'camera_id' => $camera->id,
            'camera_name' => $camera->name,
            'channel' => 13,
            'rule' => 'perimeter',
            'rule_title' => 'Пересечение линии',
            'status' => 'pending',
            'recipients_total' => 0,
            'recipients_sent' => 0,
            'failure_type' => null,
            'processed_at' => null,
        ]);

        $this->assertDatabaseHas('camera_event_observations', [
            'camera_event_id' => $cameraEvent->id,
            'camera_event_source_id' => $camera->eventSources()->sole()->id,
            'transport' => 'legacy_webhook',
            'analytics_origin' => 'unknown',
            'source_channel' => 13,
            'source_rule_code' => 'perimeter',
            'occurred_at' => null,
            'external_event_id' => null,
            'object_type' => null,
            'bounding_box' => null,
        ]);

        Storage::disk('local')->assertExists(
            app(CameraEventImageStore::class)->path((int) $cameraEvent->id, 'fallback_snapshot'),
        );

        $this->assertSame(
            file_get_contents(base_path('tests/Fixtures/scene.jpg')),
            Storage::disk('local')->get(
                app(CameraEventImageStore::class)->path((int) $cameraEvent->id, 'fallback_snapshot'),
            ),
        );

        Http::assertSent(fn ($request): bool => $request->method() === 'GET'
            && $request->url() === 'http://camera.test/cgi-bin/snapshot.cgi?channel=13');

        Queue::assertPushed(
            ProcessCameraEvent::class,
            fn (ProcessCameraEvent $job): bool => $job->cameraId === $camera->id
                && $job->channel === 13
                && $job->cameraEventId === $cameraEvent->id,
        );

        Log::shouldHaveReceived('info')
            ->once()
            ->with('Dahua IVS webhook accepted', [
                'camera_id' => $camera->id,
                'camera_name' => $camera->name,
                'event' => 'ivs',
                'channel' => 13,
                'rule' => 'perimeter',
            ]);
    }

    public function test_active_camera_can_send_webhook_with_url_token_without_basic_auth(): void
    {
        $camera = Camera::factory()->create([
            'channel' => 13,
            'is_active' => true,
        ]);

        Queue::fake();

        $this->get('/webhooks/dahua?' . http_build_query([
            'camera' => $camera->id,
            'token' => $camera->webhook_token,
            'event' => 'ivs',
            'channel' => 13,
            'rule' => 'perimeter',
        ]))
            ->assertOk()
            ->assertContent('OK');

        $cameraEvent = CameraEvent::query()->firstOrFail();

        $this->assertSame($camera->id, $cameraEvent->camera_id);
        $this->assertSame('perimeter', $cameraEvent->rule);

        Queue::assertPushed(
            ProcessCameraEvent::class,
            fn (ProcessCameraEvent $job): bool => $job->cameraId === $camera->id
                && $job->cameraEventId === $cameraEvent->id,
        );
    }

    public function test_snapshot_failure_is_recorded_without_dispatch_and_can_be_retried(): void
    {
        $username = 'snapshot-failure-user';
        $password = 'snapshot-failure-password';
        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        $this->snapshotResponses = [
            Http::response('Invalid Authority!', 401, ['Content-Type' => 'text/plain']),
            Http::response(file_get_contents(base_path('tests/Fixtures/scene.jpg')), 200, ['Content-Type' => 'image/jpeg']),
        ];

        Queue::fake();
        Log::spy();

        $failedResponse = $this->withBasicAuth($username, $password)->get($url);

        $failedResponse->assertStatus(503);
        $failedResponse->assertContent('Snapshot unavailable');
        Queue::assertNothingPushed();

        $failedEvent = CameraEvent::query()->firstOrFail();

        $this->assertSame('failed', $failedEvent->status);
        $this->assertNotNull($failedEvent->failure_type);
        $this->assertNotNull($failedEvent->processed_at);
        Storage::disk('local')->assertMissing(
            app(CameraEventImageStore::class)->path((int) $failedEvent->id, 'fallback_snapshot'),
        );

        $retryResponse = $this->withBasicAuth($username, $password)->get($url);

        $retryResponse->assertOk();
        $retryResponse->assertContent('OK');
        Queue::assertPushed(ProcessCameraEvent::class, 1);
        $this->assertDatabaseCount('camera_events', 2);

        $retriedEvent = CameraEvent::query()->latest('id')->firstOrFail();

        Storage::disk('local')->assertExists(
            app(CameraEventImageStore::class)->path((int) $retriedEvent->id, 'fallback_snapshot'),
        );

        Log::shouldHaveReceived('error')
            ->once()
            ->with('Dahua webhook snapshot capture failed', [
                'camera_event_id' => $failedEvent->id,
                'camera_id' => $failedEvent->camera_id,
                'failure_type' => $failedEvent->failure_type,
            ]);
    }

    public function test_wrong_webhook_url_token_is_rejected(): void
    {
        $camera = Camera::factory()->create([
            'channel' => 13,
            'is_active' => true,
        ]);

        Queue::fake();
        Log::spy();

        $this->get('/webhooks/dahua?' . http_build_query([
            'camera' => $camera->id,
            'token' => 'wrong-token',
            'event' => 'ivs',
            'channel' => 13,
            'rule' => 'perimeter',
        ]))
            ->assertUnauthorized()
            ->assertContent('Unauthorized');

        Queue::assertNothingPushed();
        $this->assertDatabaseEmpty('camera_events');

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Dahua webhook rejected', [
                'reason' => 'credentials_invalid',
                'authorization_scheme' => 'token',
            ]);
    }

    public function test_queued_job_payload_does_not_contain_integration_secrets(): void
    {
        $webhookUsername = 'sensitive-webhook-username';
        $webhookPassword = 'sensitive-webhook-password';
        $dahuaUsername = 'sensitive-dahua-username';
        $dahuaPassword = 'sensitive-dahua-password';
        $maxToken = 'sensitive-max-token';

        $camera = Camera::factory()->create([
            'snapshot_username' => $dahuaUsername,
            'snapshot_password' => $dahuaPassword,
            'webhook_username' => $webhookUsername,
            'webhook_password' => $webhookPassword,
            'is_active' => true,
        ]);

        config([
            'queue.default' => 'database',
            'services.max.token' => $maxToken,
        ]);

        $this->withBasicAuth($webhookUsername, $webhookPassword)
            ->get('/webhooks/dahua?event=ivs&channel=13&rule=perimeter')
            ->assertOk();

        $payload = DB::table('jobs')->value('payload');

        $this->assertIsString($payload);
        $decodedPayload = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(ProcessCameraEvent::class, $decodedPayload['displayName']);
        $this->assertStringNotContainsString($webhookUsername, $payload);
        $this->assertStringNotContainsString($webhookPassword, $payload);
        $this->assertStringNotContainsString($camera->webhook_token, $payload);
        $this->assertStringNotContainsString($dahuaUsername, $payload);
        $this->assertStringNotContainsString($dahuaPassword, $payload);
        $this->assertStringNotContainsString($maxToken, $payload);
        $this->assertStringNotContainsString(base64_encode(file_get_contents(base_path('tests/Fixtures/scene.jpg'))), $payload);
    }

    public function test_arbitrary_authorization_header_is_not_copied_to_the_log(): void
    {
        Log::spy();

        $this->withHeader('Authorization', 'synthetic-opaque-secret')
            ->get('/webhooks/dahua?event=ivs&channel=13&rule=perimeter')
            ->assertUnauthorized();

        Log::shouldHaveReceived('warning')->once()->with('Dahua webhook rejected', [
            'reason' => 'credentials_missing_or_unsupported',
            'authorization_scheme' => 'unsupported',
        ]);
    }

    public function test_request_without_basic_credentials_is_rejected(): void
    {
        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Log::spy();

        $response = $this->get($url);

        $response->assertStatus(401);

        $response->assertContent('Unauthorized');
        $response->assertHeader('WWW-Authenticate', 'Basic realm="max-notify"');

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Dahua webhook rejected', [
                'reason' => 'credentials_missing_or_unsupported',
                'authorization_scheme' => 'none',
            ]);
    }

    public function test_unknown_webhook_username_is_rejected(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        $response = $this->withBasicAuth('Новый пользователь', $password)->get($url);

        $response->assertStatus(401);

        $response->assertContent('Unauthorized');
        $response->assertHeader('WWW-Authenticate', 'Basic realm="max-notify"');
    }

    public function test_wrong_webhook_password_is_rejected(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        Log::spy();

        $response = $this->withBasicAuth($username, 'Новый пароль')->get($url);

        $response->assertStatus(401);

        $response->assertContent('Unauthorized');
        $response->assertHeader('WWW-Authenticate', 'Basic realm="max-notify"');

        Log::shouldHaveReceived('warning')
            ->once()
            ->with('Dahua webhook rejected', [
                'reason' => 'credentials_invalid',
                'authorization_scheme' => 'basic',
            ]);
    }

    public function test_inactive_camera_is_rejected(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => false,
        ]);

        $response = $this->withBasicAuth($username, $password)->get($url);

        $response->assertStatus(401);

        $response->assertContent('Unauthorized');
    }

    public function test_authenticated_request_rejects_non_ivs_event(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=smd&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        $response = $this->withBasicAuth($username, $password)->get($url);

        $response->assertStatus(400);

        $response->assertContent('Invalid webhook request');
    }

    public function test_authenticated_request_rejects_non_integer_channel(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=abc&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        $response = $this->withBasicAuth($username, $password)->get($url);

        $response->assertStatus(400);

        $response->assertContent('Invalid webhook request');
    }

    public function test_authenticated_request_rejects_channel_that_does_not_belong_to_camera(): void
    {
        $username = 'user';
        $password = 'password';

        Camera::factory()->create([
            'channel' => 13,
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        Queue::fake();

        $response = $this->withBasicAuth($username, $password)
            ->get('/webhooks/dahua?event=ivs&channel=14&rule=line_crossed');

        $response->assertBadRequest();
        $response->assertContent('Invalid webhook request');

        Queue::assertNothingPushed();
        $this->assertDatabaseEmpty('camera_events');
    }

    public function test_authenticated_request_rejects_missing_rule(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        $response = $this->withBasicAuth($username, $password)->get($url);

        $response->assertStatus(400);

        $response->assertContent('Invalid webhook request');
    }

    public function test_authenticated_webhook_is_ignored_outside_camera_notification_window(): void
    {
        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        $username = 'user';

        $password = 'password';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'notify_from' => '21:00',
            'notify_until' => '06:00',
            'is_active' => true,
        ]);

        $time = CarbonImmutable::create(
            2026,
            9,
            28,
            12,
            0,
            0,
            'Europe/Moscow',
        );

        $this->travelTo($time);

        Queue::fake();

        $response = $this->withBasicAuth($username, $password)->get($url);

        $response->assertStatus(200);

        $response->assertContent('Ignored');

        Queue::assertNotPushed(ProcessCameraEvent::class);

        $this->assertDatabaseCount('camera_events', 0);
    }

    public function test_authenticated_webhook_is_accepted_inside_camera_notification_window(): void
    {
        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        $username = 'user';

        $password = 'password';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'notify_from' => '21:00',
            'notify_until' => '06:00',
            'is_active' => true,
        ]);

        $time = CarbonImmutable::create(
            2026,
            9,
            28,
            22,
            0,
            0,
            'Europe/Moscow',
        );

        $this->travelTo($time);

        $response = $this->withBasicAuth($username, $password)->get($url);

        $response->assertStatus(200);

        $response->assertContent('OK');
    }

    public function test_duplicate_authenticated_webhook_is_ignored_inside_duplicate_window(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        config(['cache.default' => 'database']);

        Queue::fake();

        $firstResponse = $this->withBasicAuth($username, $password)->get($url);

        $secondResponse = $this->withBasicAuth($username, $password)->get($url);

        $firstResponse->assertOk();
        $firstResponse->assertContent('OK');

        $secondResponse->assertOk();
        $secondResponse->assertContent('Ignored');

        Queue::assertPushed(ProcessCameraEvent::class, 1);

        $this->assertDatabaseCount('camera_events', 1);
    }

    public function test_identical_webhook_is_accepted_after_duplicate_window_expires(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        $time = CarbonImmutable::create(
            2026,
            10,
            13,
            12,
            0,
            0,
            'Europe/Moscow',
        );

        $this->travelTo($time);

        Queue::fake();

        $firstResponse = $this->withBasicAuth($username, $password)->get($url);

        $this->travelTo($time->addSeconds(6));

        $secondResponse = $this->withBasicAuth($username, $password)->get($url);

        $firstResponse->assertOk();
        $firstResponse->assertContent('OK');

        $secondResponse->assertOk();
        $secondResponse->assertContent('OK');

        Queue::assertPushed(ProcessCameraEvent::class, 2);
    }

    public function test_different_camera_channel_or_rule_are_not_duplicates(): void
    {
        $firstUsername = 'first-user';

        $secondUsername = 'second-user';

        $password = 'password';

        Camera::factory()->create([
            'webhook_username' => $firstUsername,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        Camera::factory()->create([
            'webhook_username' => $secondUsername,
            'webhook_password' => $password,
            'is_active' => true,
        ]);

        Queue::fake();

        $responses = [
            $this->withBasicAuth($firstUsername, $password)
                ->get('/webhooks/dahua?event=ivs&channel=13&rule=perimeter'),
            $this->withBasicAuth($firstUsername, $password)
                ->get('/webhooks/dahua?event=ivs&channel=14&rule=perimeter'),
            $this->withBasicAuth($firstUsername, $password)
                ->get('/webhooks/dahua?event=ivs&channel=13&rule=intrusion'),
            $this->withBasicAuth($secondUsername, $password)
                ->get('/webhooks/dahua?event=ivs&channel=13&rule=perimeter'),
        ];

        foreach ($responses as $response) {
            $response->assertOk();
            $response->assertContent('OK');
        }

        Queue::assertPushed(ProcessCameraEvent::class, 4);
    }

    public function test_webhook_outside_notification_window_does_not_claim_duplicate_key(): void
    {
        $username = 'user';

        $password = 'password';

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => $password,
            'notify_from' => '21:00',
            'notify_until' => '06:00',
            'is_active' => true,
        ]);

        $time = CarbonImmutable::create(
            2026,
            10,
            13,
            12,
            0,
            0,
            'Europe/Moscow',
        );

        $this->travelTo($time);

        Queue::fake();

        $ignoredResponse = $this->withBasicAuth($username, $password)->get($url);

        $this->travelTo($time->setTime(22, 0));

        $acceptedResponse = $this->withBasicAuth($username, $password)->get($url);

        $ignoredResponse->assertOk();
        $ignoredResponse->assertContent('Ignored');

        $acceptedResponse->assertOk();
        $acceptedResponse->assertContent('OK');

        Queue::assertPushed(ProcessCameraEvent::class, 1);
    }

    public function test_repeated_requests_for_same_webhook_username_are_rate_limited(): void
    {
        $username = 'rate-limited-user';

        Camera::factory()->create([
            'webhook_username' => $username,
            'webhook_password' => 'correct-password',
            'is_active' => true,
        ]);

        config([
            'services.dahua.webhook_username_limit_per_minute' => 2,
            'services.dahua.webhook_ip_limit_per_minute' => 100,
        ]);

        Queue::fake();

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        $firstResponse = $this->withBasicAuth($username, 'wrong-password')->get($url);
        $secondResponse = $this->withBasicAuth($username, 'wrong-password')->get($url);
        $limitedResponse = $this->withBasicAuth($username, 'wrong-password')->get($url);

        $firstResponse->assertUnauthorized();
        $secondResponse->assertUnauthorized();
        $limitedResponse->assertTooManyRequests();
        $limitedResponse->assertHeader('Retry-After');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('camera_events', 0);
    }

    public function test_webhook_username_rate_limit_buckets_are_independent(): void
    {
        config([
            'services.dahua.webhook_username_limit_per_minute' => 1,
            'services.dahua.webhook_ip_limit_per_minute' => 100,
        ]);

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        $firstUsernameResponse = $this->withBasicAuth('first-user', 'password')->get($url);
        $secondUsernameResponse = $this->withBasicAuth('second-user', 'password')->get($url);
        $limitedFirstUsernameResponse = $this->withBasicAuth('first-user', 'password')->get($url);

        $firstUsernameResponse->assertUnauthorized();
        $secondUsernameResponse->assertUnauthorized();
        $limitedFirstUsernameResponse->assertTooManyRequests();
    }

    public function test_webhook_ip_rate_limit_caps_requests_across_usernames(): void
    {
        config([
            'services.dahua.webhook_username_limit_per_minute' => 100,
            'services.dahua.webhook_ip_limit_per_minute' => 2,
        ]);

        $url = '/webhooks/dahua?event=ivs&channel=13&rule=perimeter';

        $firstResponse = $this->withBasicAuth('first-user', 'password')->get($url);
        $secondResponse = $this->withBasicAuth('second-user', 'password')->get($url);
        $limitedResponse = $this->withBasicAuth('third-user', 'password')->get($url);

        $firstResponse->assertUnauthorized();
        $secondResponse->assertUnauthorized();
        $limitedResponse->assertTooManyRequests();
    }
}
