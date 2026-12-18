<?php

use App\Services\DahuaCgi\SnapEventPair;

test('heartbeat preserves the current metadata but cannot extend its deadline', function () {
    $metadata = "Events[0].EventBaseInfo.Code=CrossLineDetection\r\nEvents[0].Channel=0";
    $pair = new SnapEventPair;
    expect($pair->accept('text/plain', $metadata, 100))->toBeNull()
        ->and($pair->accept('text/plain', 'Heartbeat', 10_000_000_100))->toBeNull()
        ->and($pair->accept('image/jpeg', 'body', 14_000_000_100))->toBe(['EventBaseInfo.Code' => 'CrossLineDetection', 'Channel' => '0'])
        ->and($pair->isPending())->toBeFalse();

    $pair->accept('text/plain', $metadata, 20_000_000_100);
    $pair->accept('text/plain', 'Heartbeat', 34_000_000_100);
    expect(fn () => $pair->checkDeadline(35_000_000_100))->toThrow(UnexpectedValueException::class, 'cgi_image_timeout')
        ->and(fn () => new SnapEventPair()->accept('image/jpeg', 'orphan', 36_000_000_100))
        ->toThrow(UnexpectedValueException::class, 'cgi_part_sequence');
});
