<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Actions\CreateInvitation;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Cleanup;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// US-TEN-07 under concurrency: real PHP processes, each with its own database connection, accept the same link (or two links of
// the same new person) at the same instant. The row of the invitation is locked, so exactly one wins; the committed data is checked.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    Queue::fake();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

/** Invites as the owner (committed, because the child processes must see it) and returns the token in the clear. */
function committedInvitation(object $tenant, string $email, string $role = 'technician'): string
{
    $tenant->run(fn () => app(CreateInvitation::class)->handle($tenant->owner, $email, $role));

    return Queue::pushed(SendInvitationEmail::class)->last()->email->token;
}

function acceptTask(string $token, string $name = 'Pessoa Concorrente'): array
{
    return ['token' => $token, 'name' => $name, 'password' => 'uma frase longa e unica para a Ana 2026'];
}

test('six processes accept the same link at the same instant: one account, one link, one event, five answers of 410', function (): void {
    $token = committedInvitation($this->a, 'corrida@example.test');

    $lines = ParallelWorkers::run(array_fill(0, 6, [acceptTask($token)]), script: __DIR__.'/../../Support/accept-invitation-worker.php');

    $ok = array_values(array_filter($lines, fn (array $line): bool => $line['ok']));
    $refused = array_values(array_filter($lines, fn (array $line): bool => ! $line['ok']));
    expect($lines)->toHaveCount(6)->and($ok)->toHaveCount(1)->and($refused)->toHaveCount(5)
        ->and(array_unique(array_column($refused, 'error')))->toBe(['invitation_invalid'])
        ->and(count(array_unique(array_column($lines, 'pid'))))->toBe(6);

    expect(User::query()->where('email', 'corrida@example.test')->count())->toBe(1)
        ->and($ok[0]['user_id'])->toBe((string) User::query()->where('email', 'corrida@example.test')->value('id'));
    $this->a->run(function () use ($ok): void {
        expect(CompanyUser::query()->where('user_id', $ok[0]['user_id'])->count())->toBe(1)
            ->and(Invitation::query()->whereNotNull('accepted_at')->count())->toBe(1)
            ->and(AuditLog::query()->where('event_type', 'invitation.accepted')->count())->toBe(1);
    });
});

test('the same new person with two links, one from each company, at the same instant: one company wins, the other is refused as a conflict', function (): void {
    $tokenA = committedInvitation($this->a, 'duas.empresas@example.test');
    $tokenB = committedInvitation($this->b, 'duas.empresas@example.test', 'dispatcher');

    $lines = ParallelWorkers::run([[acceptTask($tokenA)], [acceptTask($tokenB)]], script: __DIR__.'/../../Support/accept-invitation-worker.php');

    $ok = array_values(array_filter($lines, fn (array $line): bool => $line['ok']));
    $refused = array_values(array_filter($lines, fn (array $line): bool => ! $line['ok']));
    expect($ok)->toHaveCount(1)->and($refused)->toHaveCount(1)->and($refused[0]['error'])->toBe('invitation_account_conflict');

    $userId = (string) User::query()->where('email', 'duas.empresas@example.test')->value('id');
    $linked = array_sum([
        $this->a->run(fn () => CompanyUser::query()->where('user_id', $userId)->count()),
        $this->b->run(fn () => CompanyUser::query()->where('user_id', $userId)->count()),
    ]);
    expect(User::query()->where('email', 'duas.empresas@example.test')->count())->toBe(1)->and($linked)->toBe(1);
});
