<?php

/*
 * Child process of the logo confirmation race test: writes two different objects of the same size over the same key, one after
 * the other as fast as it can, until the deadline. Usage: php alternate-puts-worker.php '<json {key, a, b, until}>' (a and b in base64).
 */

use Illuminate\Contracts\Console\Kernel;
use Tests\Support\Files\StorageProbe;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
$bodies = [base64_decode($job['a']), base64_decode($job['b'])];

$writes = 0;
while (microtime(true) < $job['until']) {
    StorageProbe::putObject($job['key'], $bodies[$writes % 2], 'image/png');
    $writes++;
    // a pause that keeps the storage engine from being flooded, and still far shorter than a confirmation
    usleep(20000);
}

echo json_encode(['writes' => $writes]), "\n";
