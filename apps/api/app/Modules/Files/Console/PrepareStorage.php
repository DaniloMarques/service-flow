<?php

namespace App\Modules\Files\Console;

use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use Illuminate\Console\Command;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;

/**
 * Idempotent set up of the buckets: creates a missing bucket and applies the CORS rule that lets the app origin PUT
 * straight to it (and only PUT: no GET, no DELETE from a page). The bucket stays private. Run by `make up`.
 */
class PrepareStorage extends Command
{
    protected $signature = 'storage:prepare {--bucket=* : Bucket names (default: the configured bucket and, outside production, the test bucket)}';

    protected $description = 'Create the private bucket(s) if missing and apply the CORS rule for direct uploads';

    public function handle(): int
    {
        $adapter = Storage::disk('s3');
        if (! $adapter instanceof AwsS3V3Adapter) {
            $this->error('The s3 disk is not configured.');

            return self::FAILURE;
        }

        $client = $adapter->getClient();
        /** @var list<string> $origins */
        $origins = config('serviceflow.storage.cors_origins');

        foreach ($this->buckets() as $bucket) {
            $this->ensureBucket($client, $bucket);
            $client->putBucketCors([
                'Bucket' => $bucket,
                'CORSConfiguration' => ['CORSRules' => [[
                    'AllowedOrigins' => $origins,
                    'AllowedMethods' => ['PUT'],
                    'AllowedHeaders' => ['Content-Type'],
                    'ExposeHeaders' => ['ETag'],
                    'MaxAgeSeconds' => 600,
                ]]],
            ]);
            $this->info("Bucket [$bucket] ready: private, CORS PUT from ".implode(', ', $origins));
        }

        return self::SUCCESS;
    }

    /** @return list<string> */
    private function buckets(): array
    {
        /** @var list<string> $given */
        $given = (array) $this->option('bucket');
        if ($given !== []) {
            return $given;
        }

        $buckets = [(string) config('filesystems.disks.s3.bucket')];
        $test = config('serviceflow.storage.test_bucket');
        if (is_string($test) && $test !== '' && ! app()->isProduction()) {
            $buckets[] = $test;
        }

        return array_values(array_unique($buckets));
    }

    private function ensureBucket(S3Client $client, string $bucket): void
    {
        try {
            $client->headBucket(['Bucket' => $bucket]);
        } catch (AwsException $e) {
            if ($e->getStatusCode() !== 404) {
                throw $e;
            }
            $client->createBucket(['Bucket' => $bucket]);
        }
    }
}
