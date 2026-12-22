<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Actions\CreateInvitation;
use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use App\Modules\Workforce\Actions\CreateTechnician;
use App\Modules\Workforce\Models\Technician;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Cleanup;
use Tests\Support\Orders;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// The order of locks, the link first and then the profile, is proved by what a MISSING lock lets through,
// with a window that does not depend on the speed of the machine. A real process holds one lock for 2 seconds and then commits what a
// real action would have committed; the action under test starts half a second later. With its lock it waits and reads the committed
// state; without it, it reads the state from before the commit and acts on it.
//
// AcceptInvitation reads the link of a former member. ReactivateUser reads the link. DeactivateUser
// takes the lock of the profile before it reads the orders, so an order that is committed while it waits is seen.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    Queue::fake();
    $this->a = Tenants::create('Empresa A');
    // a technician of the company, with the profile, committed (the child processes must see it)
    $this->tech = $this->a->addMember('technician');
    $this->userId = (string) $this->tech->getKey();
    $this->profile = $this->a->run(fn () => (string) app(CreateTechnician::class)->handle(['user_id' => $this->userId])->getKey());
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

function lockTask(object $test, string $type, array $extra = []): array
{
    return [['company' => $test->a->id(), 'actor' => (string) $test->a->owner->getKey(), 'user' => $test->userId, 'technician' => $test->profile, 'type' => $type, 'pair' => 0, ...$extra]];
}

function runLockTasks(array ...$tasks): array
{
    return ParallelWorkers::run($tasks, bootSeconds: 5.0, script: __DIR__.'/../../Support/lifecycle-worker.php');
}

function stateOf(object $test): array
{
    return $test->a->run(function () use ($test): array {
        $link = CompanyUser::query()->where('user_id', $test->userId)->sole();

        return ['role' => $link->role_key, 'link' => $link->status, 'profile' => (bool) Technician::withTrashed()->findOrFail($test->profile)->is_active];
    });
}

test('the acceptance of an invitation as a dispatcher reads the link under its lock: a reactivation that commits first wins, and no dispatcher keeps an active technician profile', function (): void {
    $this->a->run(fn () => app(DeactivateUser::class)->handle($this->a->owner, $this->userId));
    $this->a->run(fn () => app(CreateInvitation::class)->handle($this->a->owner, $this->tech->email, 'dispatcher'));
    $token = Queue::pushed(SendInvitationEmail::class)->last()->email->token;

    $lines = runLockTasks(lockTask($this, 'hold_link', ['hold_ms' => 2000]), lockTask($this, 'accept', ['token' => $token, 'delay_ms' => 600]));

    $accept = collect($lines)->first(fn (array $line): bool => $line['type'] === 'accept');
    // after the reactivation the person is an active member: there is nothing left to accept (the same 410 as any link that no longer works)
    expect($accept['ok'])->toBeFalse()->and($accept['error'])->toBe('invitation_invalid')
        ->and(stateOf($this))->toBe(['role' => 'technician', 'link' => 'active', 'profile' => true]);
});

test('ReactivateUser reads the link under its lock: the user that another transaction has just reactivated is a 409, not a second reactivation', function (): void {
    $this->a->run(fn () => app(DeactivateUser::class)->handle($this->a->owner, $this->userId));

    $lines = runLockTasks(lockTask($this, 'hold_link', ['hold_ms' => 2000]), lockTask($this, 'reactivate_user', ['delay_ms' => 600]));

    $reactivate = collect($lines)->first(fn (array $line): bool => $line['type'] === 'reactivate_user');
    expect($reactivate['ok'])->toBeFalse()->and($reactivate['error'])->toBe('user_already_active');
    $this->a->run(fn () => expect(AuditLog::query()->where('event_type', 'user.reactivated')->count())->toBe(0));
});

test('DeactivateUser takes the lock of the profile before it reads the orders: an order that commits while it waits is seen (409), and the user stays active', function (): void {
    $order = Orders::fixtures($this->a);
    $lines = runLockTasks(lockTask($this, 'hold_profile', ['hold_ms' => 2000, 'order' => $order]), lockTask($this, 'deactivate_user', ['delay_ms' => 600]));

    $deactivate = collect($lines)->first(fn (array $line): bool => $line['type'] === 'deactivate_user');
    expect($deactivate['ok'])->toBeFalse()->and($deactivate['error'])->toBe('technician_has_active_orders')
        ->and(stateOf($this))->toBe(['role' => 'technician', 'link' => 'active', 'profile' => true]);
});
