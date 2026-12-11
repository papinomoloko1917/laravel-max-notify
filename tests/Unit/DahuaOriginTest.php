<?php

use App\Services\DahuaOrigin;

test('normalizing an origin keeps scheme and nondefault port significant', function () {
    expect(DahuaOrigin::normalize('HTTP://TEST-NVR.EXAMPLE:80/'))->toBe('http://test-nvr.example')
        ->and(DahuaOrigin::normalize('https://test-nvr.example:80'))->toBe('https://test-nvr.example:80')
        ->and(DahuaOrigin::normalize('http://[2001:0db8:0::1]:8080/'))->toBe('http://[2001:db8::1]:8080');
});

test('origins cannot carry paths, user information, fragments or an invalid port', function () {
    foreach ([
        'http://user:password@camera.test',
        'http://camera.test\\@other.test',
        'http://camera.test/cgi-bin/snapshot.cgi',
        'http://camera.test?channel=1',
        'http://camera.test#fragment',
        'http://camera.test:0',
        'ftp://camera.test',
    ] as $value) {
        expect(DahuaOrigin::normalize($value))->toBeNull();
    }
});
