<?php

namespace App\Modules\Files;

use App\Modules\Files\Attachments\AttachmentRepository;
use App\Modules\Files\Console\PrepareStorage;
use App\Modules\Files\Poc\PocAttachmentRepository;
use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\PutSigner;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use LogicException;

class FilesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ObjectStore::class, function (): ObjectStore {
            $adapter = Storage::disk('s3');
            if (! $adapter instanceof AwsS3V3Adapter) {
                throw new LogicException('The s3 disk is not configured.');
            }

            /** @var array{key: string, secret: string, region: string, bucket: string} $disk */
            $disk = config('filesystems.disks.s3');
            /** @var array{public_endpoint: string, put_ttl_seconds: int, delivery_ttl_seconds: int} $storage */
            $storage = config('serviceflow.storage');

            return new ObjectStore(
                $adapter->getClient(),
                new PutSigner($disk['key'], $disk['secret'], $disk['region'], $disk['bucket'], $storage['public_endpoint']),
                $disk['bucket'],
                $storage['put_ttl_seconds'],
                $storage['delivery_ttl_seconds'],
            );
        });

        // The proof table while the proof routes are on (the delivery proofs); otherwise the repository of the module that owns the table
        $this->app->bind(AttachmentRepository::class, function (): AttachmentRepository {
            if (self::pocAllowed((bool) config('serviceflow.files.poc_routes'), $this->app->environment())) {
                return new PocAttachmentRepository;
            }

            /** @var AttachmentRepository $repository */
            $repository = $this->app->make(AttachmentRepository::PRODUCTION);

            return $repository;
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PrepareStorage::class]);
        }

        if (self::pocAllowed((bool) config('serviceflow.files.poc_routes'), $this->app->environment())) {
            Route::middleware('stateful')->group(base_path('routes/files-poc.php'));
        }
    }

    /** The proof routes and the proof repository exist only with the flag on, and never in production. */
    public static function pocAllowed(bool $flag, string $environment): bool
    {
        return $flag && $environment !== 'production';
    }
}
