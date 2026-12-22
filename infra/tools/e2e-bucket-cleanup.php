<?php

// Clears from the DEVELOPMENT bucket the objects that the browser flows (infra/e2e/browser/flows.test.mjs) left: everything under the prefixes that arrive,
// one per line, in the environment variable E2E_PREFIXES (`companies/{company}/work-orders/{order}/`, made by `make e2e-cleanup` from the orders of the
// fictitious customers "E2E Cliente %"). It runs INSIDE the api container, with the credentials the application already has, and reads the script from
// the standard input (`php /dev/stdin`): nothing of it is installed in the image. A prefix that does not look like that is refused, so a mistake in the
// Makefile cannot empty the bucket. Prints how many objects were removed.

require '/var/www/html/vendor/autoload.php';

$bucket = (string) getenv('AWS_BUCKET');
$client = new Aws\S3\S3Client([
    'version' => 'latest',
    'region' => getenv('AWS_DEFAULT_REGION') ?: 'us-east-1',
    'endpoint' => getenv('AWS_ENDPOINT'),
    'use_path_style_endpoint' => true,
    'credentials' => ['key' => getenv('AWS_ACCESS_KEY_ID'), 'secret' => getenv('AWS_SECRET_ACCESS_KEY')],
]);

if ($bucket === '') {
    fwrite(STDERR, "refusing: no bucket configured\n");
    exit(1);
}

$removed = 0;
foreach (array_filter(array_map('trim', explode("\n", (string) getenv('E2E_PREFIXES')))) as $prefix) {
    if (preg_match('#^companies/[0-9a-f-]{36}/work-orders/[0-9a-f-]{36}/$#', $prefix) !== 1) {
        fwrite(STDERR, "refusing the prefix [$prefix]\n");
        exit(1);
    }
    foreach ($client->getPaginator('ListObjectsV2', ['Bucket' => $bucket, 'Prefix' => $prefix]) as $page) {
        foreach ($page['Contents'] ?? [] as $object) {
            $client->deleteObject(['Bucket' => $bucket, 'Key' => $object['Key']]);
            $removed++;
        }
    }
}

echo "bucket: $removed objects of the flows removed\n";
