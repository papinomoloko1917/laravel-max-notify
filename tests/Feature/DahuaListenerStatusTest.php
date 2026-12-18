<?php

use App\Services\DahuaCgi\ListenerStatus;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;

test('fresh connected status requires an exclusive owner and expires with the heartbeat', function () {
    $disk = Storage::fake('local');
    $disk->makeDirectory('dahua-listener');
    $lock = fopen($disk->path(ListenerStatus::lockPath(4)), 'c');
    expect(flock($lock, LOCK_EX | LOCK_NB))->toBeTrue();
    try {
        ListenerStatus::store(4, 'connected');
        expect(ListenerStatus::read(4))->toBe('connected');
        touch($disk->path('dahua-listener/4.status'), time() - 26);
        expect(ListenerStatus::read(4))->toBeNull();
        ListenerStatus::store(4, 'connected');
        expect(ListenerStatus::read(4))->toBe('connected');
    } finally {
        fclose($lock);
    }
    expect(ListenerStatus::read(4))->toBeNull();
});

test('status updates replace the published file, leaving concurrent readers on the previous complete record', function () {
    $disk = Storage::fake('local');
    $disk->makeDirectory('dahua-listener');
    ListenerStatus::store(4, 'authentication_failed');
    $published = $disk->path('dahua-listener/4.status');
    $old = fopen($published, 'r');
    try {
        ListenerStatus::store(4, 'disconnected');
        expect(stream_get_contents($old))->toBe('authentication_failed')
            ->and(ListenerStatus::read(4))->toBe('disconnected')
            ->and(is_file($published . '.part'))->toBeFalse();
    } finally {
        fclose($old);
    }
});

test('killing a process that owns the subscription invalidates connected immediately', function () {
    $disk = Storage::fake('local');
    $disk->makeDirectory('dahua-listener');
    $lock = $disk->path(ListenerStatus::lockPath(4));
    $worker = new Process([
        PHP_BINARY, '-r', <<<'PHP_CODE'
            $file = fopen($argv[1], 'c');
            if (! flock($file, LOCK_EX | LOCK_NB)) {
                exit(1);
            }
            echo "ready\n";
            fflush(STDOUT);
            sleep(30);
            PHP_CODE,
        $lock,
    ]);
    $worker->start();
    try {
        expect($worker->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'ready')))->toBeTrue();
        ListenerStatus::store(4, 'connected');
        expect(ListenerStatus::read(4))->toBe('connected');
        $worker->signal(SIGKILL);
        $worker->waitUntil(fn (): bool => false);
    } catch (ProcessSignaledException $exception) {
        expect($worker->getTermSignal())->toBe(SIGKILL);
    } finally {
        $worker->stop();
    }
    expect($disk->get('dahua-listener/4.status'))->toBe('connected')
        ->and(ListenerStatus::read(4))->toBeNull();
})->skip(PHP_OS_FAMILY === 'Windows', 'Requires POSIX signaling.');
