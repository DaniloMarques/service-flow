<?php

namespace Tests\Stack;

use App\Modules\Files\Storage\PutSigner;
use Aws\S3\S3Client;
use PDO;
use RuntimeException;
use Tests\Support\TestTables;

/**
 * Storage and database access of the storage stack tests, from outside the containers: the S3 endpoint is the
 * published port (STORAGE_PUBLIC_ENDPOINT, localhost:8334) and PostgreSQL is the published port too. The proof table
 * `tests_attachments` is created here as sf_owner and dropped at the end; its rows are written as sf_app inside the
 * tenant (row level security applies exactly as in the application).
 */
final class StackStorage
{
    /** @var list<string> */
    private static array $keys = [];

    private static ?PDO $app = null;

    public static function publicEndpoint(): string
    {
        return (string) getenv('STORAGE_PUBLIC_ENDPOINT');
    }

    public static function bucket(): string
    {
        return (string) getenv('AWS_BUCKET');
    }

    public static function client(): S3Client
    {
        return new S3Client([
            'version' => 'latest', 'region' => (string) getenv('AWS_DEFAULT_REGION'), 'endpoint' => self::publicEndpoint(),
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => (string) getenv('AWS_ACCESS_KEY_ID'), 'secret' => (string) getenv('AWS_SECRET_ACCESS_KEY')],
        ]);
    }

    public static function signer(): PutSigner
    {
        return new PutSigner(
            (string) getenv('AWS_ACCESS_KEY_ID'), (string) getenv('AWS_SECRET_ACCESS_KEY'),
            (string) getenv('AWS_DEFAULT_REGION'), self::bucket(), self::publicEndpoint(),
        );
    }

    /** A presigned GET for the INTERNAL host (storage:8333), only signed here, never sent there. */
    public static function internalGetPath(string $key): string
    {
        $client = new S3Client([
            'version' => 'latest', 'region' => (string) getenv('AWS_DEFAULT_REGION'), 'endpoint' => 'http://storage:8333',
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => (string) getenv('AWS_ACCESS_KEY_ID'), 'secret' => (string) getenv('AWS_SECRET_ACCESS_KEY')],
        ]);
        $uri = $client->createPresignedRequest($client->getCommand('GetObject', ['Bucket' => self::bucket(), 'Key' => $key]), '+60 seconds')->getUri();

        return $uri->getPath().'?'.$uri->getQuery();
    }

    public static function put(string $key, string $body, string $contentType): void
    {
        self::$keys[] = $key;
        self::client()->putObject(['Bucket' => self::bucket(), 'Key' => $key, 'Body' => $body, 'ContentType' => $contentType]);
    }

    public static function key(string $companyId): string
    {
        return self::$keys[] = "companies/$companyId/work-orders/".self::uuid().'/attachments/'.self::uuid();
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function createTable(): void
    {
        $owner = self::pdo((string) getenv('DB_OWNER_USERNAME'), (string) getenv('DB_OWNER_PASSWORD'));
        foreach (TestTables::attachmentsSql() as $statement) {
            $owner->exec($statement);
        }
    }

    public static function dropTable(): void
    {
        self::pdo((string) getenv('DB_OWNER_USERNAME'), (string) getenv('DB_OWNER_PASSWORD'))->exec('DROP TABLE IF EXISTS tests_attachments');
    }

    /**
     * @param  array<string, mixed>  $row
     * @return string the id of the row
     */
    public static function insert(string $companyId, array $row): string
    {
        $row += ['id' => self::uuid(), 'company_id' => $companyId, 'content_type' => 'application/pdf', 'declared_size_bytes' => 1, 'status' => 'available', 'original_filename' => 'laudo.pdf'];
        $columns = array_keys($row);
        self::inTenant($companyId, function (PDO $pdo) use ($columns, $row): void {
            $pdo->prepare('INSERT INTO tests_attachments ('.implode(',', $columns).') VALUES ('.implode(',', array_fill(0, count($columns), '?')).')')->execute(array_values($row));
        });

        return (string) $row['id'];
    }

    /** @param  array<string, mixed>  $values */
    public static function update(string $companyId, string $id, array $values): void
    {
        $sets = implode(',', array_map(fn (string $column): string => "$column = ?", array_keys($values)));
        self::inTenant($companyId, function (PDO $pdo) use ($sets, $values, $id): void {
            $pdo->prepare("UPDATE tests_attachments SET $sets WHERE id = ?")->execute([...array_values($values), $id]);
        });
    }

    public static function cleanup(): void
    {
        $client = self::client();
        foreach (array_unique(self::$keys) as $key) {
            $client->deleteObject(['Bucket' => self::bucket(), 'Key' => $key]);
        }
        self::$keys = [];
    }

    private static function inTenant(string $companyId, callable $work): void
    {
        $pdo = self::$app ??= self::pdo((string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'));
        $pdo->prepare("select set_config('app.company_id', ?, false)")->execute([$companyId]);
        try {
            $work($pdo);
        } finally {
            $pdo->exec("select set_config('app.company_id', '', false)");
        }
    }

    private static function pdo(string $user, string $password): PDO
    {
        $dsn = 'pgsql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_DATABASE');

        return new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) ?? throw new RuntimeException('No database.');
    }
}
