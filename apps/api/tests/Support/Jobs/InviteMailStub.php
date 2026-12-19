<?php

namespace Tests\Support\Jobs;

use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Support\Queue\RedactsJobFailures;
use App\Support\Queue\UsesQueueProfile;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use RuntimeException;

/**
 * Stand-in for the invitation e-mail job of MVP (sequences.md L-A2): a tenant job on the notifications queue,
 * encrypted payload carrying the token, and a failure whose original message echoes the token (as an SMTP error
 * quoting the link would). Only the infrastructure is proven here.
 */
class InviteMailStub extends TenantAwareJob implements ShouldBeEncrypted
{
    use RedactsJobFailures, UsesQueueProfile;

    public function __construct(string $companyId, public readonly string $token)
    {
        parent::__construct($companyId);
        $this->applyQueueProfile();
        $this->tries = 1;
    }

    public function handle(): void
    {
        $this->guarded(function (): void {
            throw new RuntimeException('SMTP rejected the message: https://app.example.test/invitations/'.$this->token.' (550)');
        });
    }

    protected function profileQueue(): string
    {
        return 'notifications';
    }

    protected function secrets(): array
    {
        return [$this->token];
    }
}
