<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

test('forwarded headers from the proxy are trusted and CORS headers are not added', function (): void {
    Route::get('/api/_test/client', fn (Request $request) => response()->json([
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
        'host' => $request->getHost(),
    ]));

    $response = $this->withServerVariables(['REMOTE_ADDR' => '172.19.0.9'])
        ->getJson('/api/_test/client', [
            'X-Forwarded-For' => '203.0.113.7',
            'X-Forwarded-Proto' => 'https',
            'X-Forwarded-Host' => 'app.example.test',
            'Origin' => 'http://other.example.test',
        ]);

    $response->assertOk()->assertExactJson(['ip' => '203.0.113.7', 'secure' => true, 'host' => 'app.example.test']);
    expect($response->headers->has('Access-Control-Allow-Origin'))->toBeFalse();
});
