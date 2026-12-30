<?php

use App\Jobs\ProcessCameraEvent;
use App\Models\Camera;
use App\Models\CameraEvent;
use App\Models\Client;
use App\Models\MaxBotSetting;
use App\Models\MaxDelivery;
use App\Models\User;
use App\Services\CameraEvents\CameraEventIngestion;
use App\Services\CameraEvents\Images\CameraEventImages;
use App\Services\CameraEvents\IngestionResult;
use App\Services\CameraOperations;
use App\Services\MaxBotToken;
use App\Services\MaxDelivery\DeliveryLedger;
use App\Services\MaxDelivery\DeliveryReview;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

require_once __DIR__ . '/../Fixtures/synthetic-jpeg.php';

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['services.max.token' => 'test-private-bot', 'services.max.base_url' => 'https://platform-api2.max.ru']);
    $this->freezeTime();
});

function deliveryFixture(int $count = 1): CameraEvent
{
    $camera = Camera::factory()->create(['channel' => 7, 'is_active' => true]);
    $camera->rules()->create(['code' => 'line', 'title' => 'Линия']);
    $camera->clients()->attach(Client::factory()->count($count)->sequence(fn ($s) => ['max_chat_id' => 100 + $s->index])->create());
    $camera->eventSources()->update(['mode' => 'disabled']);
    $source = $camera->eventSources()->create([
        'name' => 'Synthetic', 'transport' => 'netsdk', 'analytics_origin' => 'camera', 'source_channel' => 1, 'mode' => 'active',
    ]);
    expect(app(CameraEventIngestion::class)->ingest($source->id,
        ['event_type' => 'ivs', 'source_channel' => 1, 'source_rule_code' => 'line'], CarbonImmutable::now(),
        images: new CameraEventImages(syntheticEventJpeg(320, 180))))->toBe(IngestionResult::Accepted);
    $event = $camera->cameraEvents()->sole();
    expect($event->deliveries()->count())->toBe($count);

    return $event;
}

function deliveryRun(): ProcessCameraEvent
{
    $job = DB::table('jobs')->sole();
    $command = unserialize(json_decode($job->payload, true, flags: JSON_THROW_ON_ERROR)['data']['command'], ['allowed_classes' => [ProcessCameraEvent::class]]);
    DB::table('jobs')->where('id', $job->id)->delete();
    app()->call([$command, 'handle']);

    return $command;
}

function deliveryFake(callable $send, ?callable $upload = null): void
{
    Http::fake([
        'https://platform-api2.max.ru/uploads*' => $upload ?? Http::response(['url' => 'https://iu.oneme.ru/uploadImage?sig=test-private-url']),
        'https://iu.oneme.ru/uploadImage*' => Http::response(['photos' => [['token' => 'test-private-media']]]),
        'https://platform-api2.max.ru/messages*' => $send,
    ]);
}

test('ten clients share one JPEG and only two safe rejections are retried', function () {
    $event = deliveryFixture(10);
    $calls = [];
    deliveryFake(function (Request $request) use (&$calls) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        $chat = (int) $query['chat_id'];
        $calls[$chat] = ($calls[$chat] ?? 0) + 1;
        if ($calls[$chat] === 1 && $chat === 100) {
            return Http::response(['code' => 'attachment.not.ready'], 400);
        }
        if ($calls[$chat] === 1 && $chat === 101) {
            return Http::response('test-private-body', 429, ['Retry-After' => '75']);
        }

        return Http::response(['message' => ['body' => ['mid' => 'ok-' . $chat]]]);
    });
    $job = deliveryRun();
    $event->refresh();
    expect($event->recipients_sent)->toBe(8)
        ->and($event->status)->toBe('pending')
        ->and($event->deliveries()->where('status', 'retry')->count())->toBe(2)
        ->and($event->deliveries()->where('chat_id', 100)->sole()->next_attempt_at - now()->getTimestamp())->toBeBetween(30, 60)
        ->and($event->deliveries()->where('chat_id', 101)->sole()->next_attempt_at - now()->getTimestamp())->toBeBetween(75, 80)
        ->and($event->max_media_token)->toBe('test-private-media')
        ->and($event->getRawOriginal('max_media_token') . $event->toJson() . MaxDelivery::all()->toJson() . DB::table('jobs')->sole()->payload)
        ->not->toContain('test-private-');
    app()->call([$job, 'handle']);
    expect(array_sum($calls))->toBe(10);
    $this->travel(85)->seconds();
    deliveryRun();
    app()->call([$job, 'handle']);
    expect($event->fresh()->status)->toBe('completed')
        ->and($event->fresh()->max_media_token)->toBeNull()
        ->and($event->deliveries()->whereNotNull('message_id')->count())->toBe(10)
        ->and($event->deliveries()->sum('attempts'))->toEqual(12)
        ->and($calls[100])->toBe(2)->and($calls[101])->toBe(2)
        ->and(array_sum($calls))->toBe(12)
        ->and($event->images()->where('selected_for_max', true)->count())->toBe(1);
    Http::assertSentCount(14);
    $this->assertDatabaseCount('jobs', 0);
});

test('classifies errors according to the point of possible acceptance', function ($failure, bool $upload, string $state, string $code) {
    $event = deliveryFixture();
    $error = fn () => match (true) {
        is_int($failure) => Http::response(['message' => 'test-private-body'], $failure),
        $failure === 'lost' => Http::response([], 200),
        $failure === 'destination_dns_unavailable' => throw new UnexpectedValueException($failure),
        default => throw new ConnectionException($failure),
    };
    deliveryFake($error, $upload ? $error : null);
    $job = deliveryRun();
    app()->call([$job, 'handle']);
    $delivery = $event->deliveries()->sole();
    expect($delivery->status)->toBe($state)->and($delivery->attempts)->toBe(1)
        ->and($delivery->error_code)->toBe($code)->and($delivery->toJson())->not->toContain('test-private');
    $this->assertDatabaseCount('jobs', $state === 'retry' ? 1 : 0);
})->with([
    [401, false, 'failed', 'http_401'], [403, false, 'failed', 'http_403'], [404, false, 'failed', 'http_404'],
    [400, false, 'failed', 'http_400'], [401, true, 'failed', 'http_401'],
    [500, true, 'retry', 'http_500'], [502, true, 'retry', 'http_502'], [503, true, 'retry', 'http_503'],
    [500, false, 'unknown', 'http_500'], [502, false, 'unknown', 'http_502'], [503, false, 'unknown', 'http_503'],
    ['lost', false, 'unknown', 'response_uncertain'],
    ['outbound_before_send', false, 'retry', 'outbound_before_send'],
    ['destination_dns_unavailable', false, 'retry', 'destination_dns_unavailable'],
    ['outbound_tls_verification_failed', false, 'failed', 'tls'],
    ['outbound_connection_failed', true, 'retry', 'upload_error'],
    ['outbound_connection_failed', false, 'unknown', 'response_uncertain'],
]);

test('honours HTTP dates and caps automatic attempts', function () {
    $event = deliveryFixture();
    deliveryFake(fn () => Http::response('', 429, ['Retry-After' => gmdate(DATE_RFC7231, now()->getTimestamp() + 120)]));
    for ($i = 1; $i <= 5; $i++) {
        deliveryRun();
        $row = $event->deliveries()->sole();
        if ($i < 5) {
            expect($row->next_attempt_at)->toBeGreaterThanOrEqual(now()->getTimestamp() + 120);
        }
        $this->travel(130)->seconds();
    }
    expect($row->attempts)->toBe(5)->and($row->status)->toBe('failed')->and($row->next_attempt_at)->toBeNull();
    $this->assertDatabaseCount('jobs', 0);
});

test('queued targets cannot be substituted or reattached', function (string $change) {
    $event = deliveryFixture();
    $client = Client::sole();
    deliveryFake(fn () => Http::response('', 429));
    deliveryRun();
    match ($change) {
        'disable' => $client->update(['is_active' => false]),
        'detach' => $event->camera->clients()->detach(),
        'reattach' => [$event->camera->clients()->detach(), $event->camera->clients()->attach($client)],
        'retarget' => $client->update(['max_chat_id' => 999]),
        'delete' => $client->delete(),
    };
    $event->camera->clients()->attach(Client::factory()->create());
    $this->travel(20)->seconds();
    deliveryRun();
    expect($event->deliveries()->sole()->status)->toBe('cancelled')->and($event->fresh()->status)->toBe('skipped');
    Http::assertSentCount(3);
})->with(['disable', 'detach', 'reattach', 'retarget', 'delete']);

test('expired archive is blocked even if the file still exists', function () {
    $event = deliveryFixture();
    $this->travel(40)->days();
    deliveryRun();
    expect($event->deliveries()->sole()->error_code)->toBe('image_expired')
        ->and(app(DeliveryReview::class)->decide($event->id, MaxDelivery::sole()->id, 0, 'retry', 1))->toBeFalse();
    Http::assertNothingSent();
});

test('recovery releases interrupted preparation but fences ambiguous sends and stale owners', function () {
    $event = deliveryFixture(2);
    DB::table('jobs')->delete();
    $ledger = app(DeliveryLedger::class);
    $owner = $ledger->claim($event->id, $event->camera_id);
    expect($owner)->toBeString()->and($ledger->claim($event->id, $event->camera_id))->toBeNull();
    foreach (['preparing', 'sending'] as $i => $phase) {
        $event->deliveries()->where('chat_id', 100 + $i)->update(['status' => $phase, 'attempts' => 1, 'cycle_attempts' => 1]);
    }
    $this->travel(121)->seconds();
    $this->artisan('max:recover-deliveries --dry-run')->assertSuccessful();
    $this->assertDatabaseCount('jobs', 0);
    $this->artisan('max:recover-deliveries')->assertSuccessful();
    $this->artisan('max:recover-deliveries')->assertSuccessful();
    expect(fn () => $ledger->owned($event->id, $owner))->toThrow(RuntimeException::class, 'delivery_claim_lost');
    deliveryFake(fn () => Http::response(['message' => ['body' => ['mid' => 'recovered']]]));
    $this->travel(15)->seconds();
    deliveryRun();
    expect($event->deliveries()->where('chat_id', 101)->sole()->status)->toBe('unknown')
        ->and($event->deliveries()->where('chat_id', 100)->sole()->message_id)->toBe('recovered');
    Http::assertSentCount(3);
});

test('journal requires distinct operator decisions and rejects stale or successful retries', function () {
    $event = deliveryFixture(3);
    $user = User::factory()->create();
    $n = 0;
    deliveryFake(function () use (&$n) {
        return ++$n < 3 ? Http::response([], 502) : ($n === 3 ? Http::response([], 403) : Http::response(['message' => ['body' => ['mid' => 'ok']]]));
    });
    deliveryRun();
    [$a,$b,$c] = $event->deliveries()->orderBy('id')->get()->all();
    $component = Livewire::actingAs($user)->test('pages::events.index')->call('showDetails', $event->id)
        ->assertSeeHtml('data-mobile-delivery')->assertSee('MAX 0/3')->assertSee('Результат неизвестен')->assertSee('http_403')->assertSee('Сообщение найдено')->assertSeeHtml('wire:confirm')
        ->assertDontSee('test-private')->call('reviewDelivery', $a->id, 1, 'confirmed_sent');
    $this->assertDatabaseCount('jobs', 0);
    $review = app(DeliveryReview::class);
    expect($a->fresh()->status)->toBe('sent')->and($a->fresh()->decisions[0]['operator_id'])->toBe($user->id)
        ->and($review->decide($event->id, $a->id, 1, 'retry', $user->id))->toBeFalse()
        ->and($review->decide($event->id, $b->id, 1, 'retry', $user->id))->toBeFalse()
        ->and($review->decide($event->id, $c->id, 0, 'retry', $user->id))->toBeFalse();
    $component->call('reviewDelivery', $b->id, 1, 'confirmed_absent');
    deliveryRun();
    $component->call('reviewDelivery', $c->id, 1, 'retry');
    deliveryRun();
    expect($event->fresh()->status)->toBe('completed')->and($n)->toBe(5)
        ->and($c->fresh()->attempts)->toBe(2)->and($b->fresh()->decisions[0]['decision'])->toBe('confirmed_absent');
});

test('rollback refuses to discard delivery history', function () {
    deliveryFixture();
    $migration = require database_path('migrations/2026_12_19_100000_add_max_deliveries.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Rollback would lose MAX');
    $this->assertDatabaseCount('max_deliveries', 1);
});

test('a shared upload outage is charged once per due client and a single wake-up resumes the event', function () {
    $event = deliveryFixture(4);
    $uploads = 0;
    deliveryFake(fn () => Http::response(['message' => ['body' => ['mid' => 'ok']]]), function () use (&$uploads) {
        return ++$uploads === 1 ? Http::response([], 503) : Http::response(['url' => 'https://iu.oneme.ru/uploadImage']);
    });
    deliveryRun();
    expect($uploads)->toBe(1)->and($event->deliveries()->where('status', 'retry')->where('attempts', 1)->count())->toBe(4);
    $this->assertDatabaseCount('jobs', 1);
    $this->travel(15)->seconds();
    deliveryRun();
    expect($uploads)->toBe(2)->and($event->fresh()->recipients_sent)->toBe(4)
        ->and($event->images()->where('kind', 'composite')->count())->toBe(1);
});

test('expired media is replaced without recreating the selected image or repeating success', function () {
    $event = deliveryFixture(2);
    $sent = 0;
    deliveryFake(function () use (&$sent) {
        return ++$sent === 1 ? Http::response([], 429, ['Retry-After' => '920']) : Http::response(['message' => ['body' => ['mid' => 'sent']]]);
    });
    deliveryRun();
    $id = $event->images()->where('selected_for_max', true)->sole()->id;
    $this->travel(940)->seconds();
    deliveryRun();
    expect($event->images()->where('selected_for_max', true)->sole()->id)->toBe($id)
        ->and($sent)->toBe(3)->and($event->fresh()->status)->toBe('completed');
    Http::assertSentCount(7);
});

test('a recipient removed during upload is not sent a message', function () {
    $event = deliveryFixture();
    deliveryFake(fn () => Http::response([], 500), function () use ($event) {
        $event->camera->clients()->detach();

        return Http::response(['url' => 'https://iu.oneme.ru/uploadImage']);
    });
    deliveryRun();
    expect($event->deliveries()->sole()->status)->toBe('cancelled');
    Http::assertSentCount(2);
});

function fixtureBot(): MaxBotSetting
{
    return MaxBotSetting::create(['id' => 1, 'bot_user_id' => 321, 'bot_name' => 'Demo', 'token' => 'first']);
}

test('token rotation invalidates media but preserves the verified bot identity across jobs', function () {
    $bot = fixtureBot();
    $token = app(MaxBotToken::class);
    expect($token->get())->toBe('first');
    $event = deliveryFixture();
    $count = 0;
    deliveryFake(function (Request $req) use (&$count) {
        if (++$count === 1) {
            return Http::response([], 429);
        }

        return Http::response(['message' => ['body' => ['mid' => 'ok']]]);
    });
    deliveryRun();
    $bot->update(['token' => 'second']);
    expect($token->get())->toBe('second');
    $this->travel(15)->seconds();
    deliveryRun();
    Http::assertSentCount(6);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'second') && str_contains($r->url(), '/messages'));
    expect($event->fresh()->status)->toBe('completed');
});

test('a different bot cannot inherit queued or in-flight deliveries', function (string $phase) {
    $bot = fixtureBot();
    $event = deliveryFixture(2);
    $replace = fn () => $bot->update(['token' => 'new-secret', 'bot_user_id' => 999]);
    if ($phase === 'queued') {
        $replace();
    }
    deliveryFake(function () use ($phase, $replace) {
        if ($phase === 'sending') {
            $replace();
        }

        return Http::response(['message' => ['body' => ['mid' => 'ok']]]);
    }, function () use ($phase, $replace) {
        if ($phase === 'upload') {
            $replace();
        }

        return Http::response(['url' => 'https://iu.oneme.ru/uploadImage']);
    });
    deliveryRun();
    Http::assertNotSent(fn (Request $r) => $r->hasHeader('Authorization', 'new-secret'));
    $sent = $phase === 'sending' ? 1 : 0;
    expect($event->deliveries()->where('status', 'cancelled')->where('error_code', 'bot_changed')->count())->toBe(2 - $sent)
        ->and($event->fresh()->recipients_sent)->toBe($sent);
    Http::assertSentCount(match ($phase) {
        'queued' => 0,'upload' => 1,default => 3
    });
})->with(['queued', 'upload', 'sending']);

test('restoring the recipient after an opt out or address change never revives old work', function (bool $disable) {
    $event = deliveryFixture();
    $client = Client::sole();
    $client->update($disable ? ['is_active' => false] : ['max_chat_id' => 777]);
    $client->update($disable ? ['is_active' => true] : ['max_chat_id' => 100]);
    deliveryRun();
    Http::assertNothingSent();
    expect($event->deliveries()->sole()->status)->toBe('cancelled');
})->with([true, false]);

test('recovery detects missing jobs without growing a stopped database queue', function () {
    $event = deliveryFixture();
    expect($event->delivery_job_id)->toBe(DB::table('jobs')->sole()->id);
    for ($i = 0; $i < 4; $i++) {
        $this->travel(121)->seconds();
        $this->artisan('max:recover-deliveries')->assertSuccessful();
        $this->assertDatabaseCount('jobs', 1);
        if ($i === 1) {
            DB::table('jobs')->delete();
        }
    }
    expect($event->fresh()->delivery_job_id)->not->toBe($event->delivery_job_id);
});

test('rolling quota defers local pressure without using up recipient attempts', function () {
    $event = deliveryFixture(30);
    deliveryFake(fn () => Http::response(['message' => ['body' => ['mid' => 'ok']]]));
    deliveryRun();
    deliveryRun();
    expect($event->fresh()->recipients_sent)->toBe(24)
        ->and($event->deliveries()->sum('attempts'))->toEqual(24);
    Http::assertSentCount(26);
    $this->assertDatabaseCount('jobs', 1);
});

test('operator cannot move a failed delivery to a replacement bot', function () {
    $bot = fixtureBot();
    $event = deliveryFixture();
    deliveryFake(fn () => Http::response([], 403));
    deliveryRun();
    $bot->update(['bot_user_id' => 789, 'token' => 'another']);
    expect(app(DeliveryReview::class)->decide($event->id, MaxDelivery::sole()->id, 1, 'retry', 1))->toBeFalse();
    $this->assertDatabaseCount('jobs', 0);
});

test('same account token rotation between upload URL and file transfer defers the send until fresh media is available', function () {
    $bot = fixtureBot();
    $event = deliveryFixture();
    $uploads = 0;
    deliveryFake(fn () => Http::response(['message' => ['body' => ['mid' => 'rotated']]]), function () use ($bot, &$uploads) {
        if (++$uploads === 1) {
            $bot->update(['token' => 'updated']);
        }

        return Http::response(['url' => 'https://iu.oneme.ru/uploadImage']);
    });
    deliveryRun();
    expect(MaxDelivery::sole()->error_code)->toBe('token_rotated');
    $this->travel(20)->seconds();
    deliveryRun();
    expect($event->fresh()->status)->toBe('completed')->and($uploads)->toBe(2);
    Http::assertSentCount(4);
});

test('removing a camera fences queued work, retains the archive and never retries a possible send', function () {
    $this->actingAs(User::factory()->create());
    $event = deliveryFixture(4);
    $camera = $event->camera;
    $ids = [$camera->id];
    $rows = $event->deliveries()->orderBy('id')->get();
    $rows[1]->update(['status' => 'retry', 'next_attempt_at' => time() + 60]);
    $rows[2]->update(['status' => 'sending']);
    $rows[3]->update(['status' => 'unknown']);
    $stored = $event->images()->pluck('sha256')->all();
    app(CameraOperations::class)->apply('delete', $ids, CameraOperations::stamp($ids), [], true);
    deliveryRun();
    expect($event->refresh()->camera_id)->toBeNull()->and($event->images()->pluck('sha256')->all())->toBe($stored)
        ->and($event->observations()->sole()->camera_event_source_id)->toBeNull()
        ->and($event->deliveries()->orderBy('id')->pluck('status')->all())->toBe(['cancelled', 'cancelled', 'unknown', 'unknown'])
        ->and($event->delivery_check_at)->toBeNull()->and(Client::count())->toBe(4);
    Http::assertNothingSent();
});

test('deletion while a message is in flight leaves unknown and fences the next recipient', function () {
    $this->actingAs(User::factory()->create());
    $event = deliveryFixture(2);
    $ids = [$event->camera_id];
    deliveryFake(function () use ($ids) {
        app(CameraOperations::class)->apply('delete', $ids, CameraOperations::stamp($ids), [], true);

        return Http::response(['message' => ['body' => ['mid' => 'synthetic']]], 200);
    });
    $job = deliveryRun();
    app()->call([$job, 'handle']);
    expect($event->deliveries()->orderBy('id')->pluck('status')->all())->toBe(['unknown', 'cancelled']);
    Http::assertSentCount(3);
    $this->assertDatabaseCount('jobs', 0);
});
