<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Exceptions\NoTenantContext;
use Closure;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Single source of the current tenant (multi-tenancy.md 3.1 and 4.4).
 *
 * Besides the in-memory state it mirrors the tenant in the PostgreSQL session
 * (set_config 'app.company_id' and 'app.user_id', session level) so that row level
 * security applies. Lifecycle: reset at the start and at the end of every request
 * and job; any failure to reset drops the connection, so a stale tenant can never survive.
 */
final class TenantContext
{
    public const COMPANY_SETTING = 'app.company_id';

    public const USER_SETTING = 'app.user_id';

    private ?string $companyId = null;

    private ?string $userId = null;

    private ?string $roleKey = null;

    public function __construct(private readonly DatabaseManager $db) {}

    /**
     * Activates a tenant (and optionally the acting user and the role of the link).
     */
    public function set(string $companyId, ?string $userId = null, ?string $roleKey = null): void
    {
        $this->assertUuid($companyId);
        if ($userId !== null) {
            $this->assertUuid($userId);
        }

        $this->companyId = $companyId;
        $this->userId = $userId;
        $this->roleKey = $roleKey;
        $this->apply();
    }

    /**
     * Pre-tenant state: only the account is known (login lists its links, company_user policy).
     */
    public function setUser(string $userId): void
    {
        $this->assertUuid($userId);

        $this->companyId = null;
        $this->userId = $userId;
        $this->roleKey = null;
        $this->apply();
    }

    /**
     * Drops the tenant from memory and from the database session. With $force the database
     * session is reset even if this object holds no state (start of a job or request).
     */
    public function clear(bool $force = false): void
    {
        $dirty = $this->companyId !== null || $this->userId !== null;
        $this->companyId = $this->userId = $this->roleKey = null;

        if (! $dirty && ! $force) {
            return;
        }

        try {
            $this->db->connection()->unprepared('RESET '.self::COMPANY_SETTING.'; RESET '.self::USER_SETTING);
        } catch (Throwable) {
            // The session may be unusable (aborted transaction, lost link): a new session starts clean.
            $this->db->disconnect();
        }
    }

    /**
     * Runs the callback inside a tenant and restores the previous state afterwards, also on exception.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(string $companyId, Closure $callback, ?string $userId = null, ?string $roleKey = null): mixed
    {
        $previous = [$this->companyId, $this->userId, $this->roleKey];

        $this->set($companyId, $userId, $roleKey);

        try {
            return $callback();
        } finally {
            $this->restore($previous);
        }
    }

    /**
     * Runs the callback in the pre-tenant state of one account (only the "own links" branch of company_user is
     * visible), then restores whatever was active before, also on exception.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function runAsAccount(string $userId, Closure $callback): mixed
    {
        $previous = [$this->companyId, $this->userId, $this->roleKey];

        $this->setUser($userId);

        try {
            return $callback();
        } finally {
            $this->restore($previous);
        }
    }

    public function id(): string
    {
        return $this->companyId ?? throw new NoTenantContext;
    }

    public function idOrNull(): ?string
    {
        return $this->companyId;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function roleKey(): ?string
    {
        return $this->roleKey;
    }

    public function has(): bool
    {
        return $this->companyId !== null;
    }

    /**
     * @param  array{0: ?string, 1: ?string, 2: ?string}  $previous
     */
    private function restore(array $previous): void
    {
        $this->clear();
        if ($previous[0] !== null) {
            $this->set($previous[0], $previous[1], $previous[2]);
        } elseif ($previous[1] !== null) {
            $this->setUser($previous[1]);
        }
    }

    private function apply(): void
    {
        $this->db->connection()->select(
            'select set_config(?, ?, false), set_config(?, ?, false)',
            [self::COMPANY_SETTING, $this->companyId ?? '', self::USER_SETTING, $this->userId ?? ''],
        );
    }

    private function assertUuid(string $value): void
    {
        if (! Str::isUuid($value)) {
            throw new InvalidArgumentException('Tenant and user ids must be UUIDs.');
        }
    }
}
