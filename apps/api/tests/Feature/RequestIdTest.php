<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

test('a valid incoming request id is kept and returned', function (): void {
    $this->getJson('/api/health/live', ['X-Request-Id' => 'abc-123_X.y'])
        ->assertHeader('X-Request-Id', 'abc-123_X.y');
});

test('an invalid incoming request id is replaced by a generated one', function (string $bad): void {
    $response = $this->getJson('/api/health/live', ['X-Request-Id' => $bad]);

    $id = $response->headers->get('X-Request-Id');

    expect($id)->not->toBe($bad)->and($id)->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/');
})->with([
    'spaces' => 'has space',
    'too long' => str_repeat('a', 65),
    'bad characters' => 'x;drop table',
]);

test('a request id is generated when none is sent', function (): void {
    expect($this->getJson('/api/health/live')->headers->get('X-Request-Id'))
        ->toMatch('/^[0-9A-HJKMNP-TV-Z]{26}$/');
});

test('the request id appears in the structured JSON log', function (): void {
    $stream = tempnam(sys_get_temp_dir(), 'sf-log-');

    config([
        'logging.default' => 'json',
        'logging.channels.json.handler_with.stream' => $stream,
    ]);

    Route::get('/api/_test/log', function () {
        Log::info('probe message', ['order_id' => 'abc']);

        return response()->json(['ok' => true]);
    });

    $response = $this->getJson('/api/_test/log', ['X-Request-Id' => 'trace-42']);
    $response->assertOk()->assertHeader('X-Request-Id', 'trace-42');

    $line = json_decode((string) file_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);
    unlink($stream);

    expect($line)
        ->toMatchArray([
            'level' => 'info',
            'message' => 'probe message',
            'request_id' => 'trace-42',
            'env' => 'testing',
        ])
        ->and($line['timestamp'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/')
        ->and($line['context'])->toBe(['order_id' => 'abc']);
});
