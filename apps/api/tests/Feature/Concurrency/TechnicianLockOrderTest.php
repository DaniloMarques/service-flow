<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Actions\CreateTechnician;
use App\Modules\Workforce\Models\Technician;
use Tests\Support\Cleanup;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// every action that changes a member and his technician profile takes the locks in one order (the link, then the profile) and
// reads the orders after them. Before, `/technicians/{id}/deactivate` locked the profile and then the link while
// `/users/{id}/deactivate` did the opposite: 18 simultaneous pairs gave 9 `500` and 9 `deadlock detected`. Real PHP processes,
// each with its own connection, change the same person at the same instant; no outcome may be an exception, and the state that is
// left is coherent (no active profile for a link that is inactive or is not a technician).

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

/** One technician (user, link and profile) per pair. @return list<array{user: string, technician: string}> */
function makeTechnicians(object $test, int $count): array
{
    return $test->a->run(function () use ($count): array {
        $people = [];
        foreach (range(1, $count) as $n) {
            $user = User::factory()->create();
            CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']);
            $people[] = ['user' => (string) $user->getKey(), 'technician' => (string) app(CreateTechnician::class)->handle(['user_id' => (string) $user->getKey()])->getKey()];
        }

        return $people;
    });
}

function lifecycleTask(object $test, string $type, array $person, int $pair, array $extra = []): array
{
    return [['company' => $test->a->id(), 'actor' => (string) $test->a->owner->getKey(), 'type' => $type, 'pair' => $pair, ...$person, ...$extra]];
}

/** The outcomes that are an answer of the contract (a 409 or 403 of the rules), as opposed to an exception that would be a 500. */
function exceptions(array $lines): array
{
    return array_values(array_filter($lines, fn (array $line): bool => ! $line['ok'] && str_contains((string) $line['error'], '\\')));
}

function assertCoherentProfiles(object $test): void
{
    $incoherent = $test->a->run(fn () => Technician::query()->where('is_active', true)
        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('company_user')->whereColumn('company_user.user_id', 'technicians.user_id')->where('company_user.status', 'active')->where('company_user.role_key', 'technician'))
        ->count());
    expect($incoherent)->toBe(0);
}

test('18 pairs of deactivations of the same technician, through the profile and through the user, in the three crossings: no exception, no deadlock', function (): void {
    $people = makeTechnicians($this, 18);
    $tasks = [];
    foreach ($people as $pair => $person) {
        [$first, $second] = match ($pair % 3) {
            0 => [lifecycleTask($this, 'deactivate_technician', $person, $pair), lifecycleTask($this, 'deactivate_user', $person, $pair)],
            1 => [lifecycleTask($this, 'change_role', $person, $pair, ['role' => 'dispatcher']), lifecycleTask($this, 'deactivate_technician', $person, $pair)],
            default => [lifecycleTask($this, 'archive_technician', $person, $pair), lifecycleTask($this, 'deactivate_user', $person, $pair)],
        };
        $tasks[] = $first;
        $tasks[] = $second;
    }

    $lines = ParallelWorkers::run($tasks, bootSeconds: 14.0, script: __DIR__.'/../../Support/lifecycle-worker.php');

    expect($lines)->toHaveCount(36)->and(count(array_unique(array_column($lines, 'pid'))))->toBe(36)
        ->and(exceptions($lines))->toBe([], 'no 500: '.json_encode(exceptions($lines)));
    // every pair left a technician whose login and profile agree
    assertCoherentProfiles($this);
    $this->a->run(function () use ($people): void {
        foreach ($people as $person) {
            $active = Technician::withTrashed()->whereKey($person['technician'])->value('is_active');
            $link = CompanyUser::query()->where('user_id', $person['user'])->value('status');
            expect(! $active || $link === 'active')->toBeTrue();
        }
    });
});

test('18 pairs of a deactivation against a reactivation of the same technician: no exception, and an active profile always has an active technician link', function (): void {
    $people = makeTechnicians($this, 18);
    // start from inactive, so that the reactivation has something to do
    $this->a->run(function () use ($people): void {
        foreach ($people as $person) {
            CompanyUser::query()->where('user_id', $person['user'])->update(['status' => 'inactive', 'deactivated_at' => now(), 'deactivated_by' => $this->a->owner->getKey()]);
            Technician::query()->whereKey($person['technician'])->update(['is_active' => false]);
        }
    });
    $tasks = [];
    foreach ($people as $pair => $person) {
        $tasks[] = lifecycleTask($this, $pair % 2 === 0 ? 'reactivate_technician' : 'reactivate_user', $person, $pair);
        $tasks[] = lifecycleTask($this, $pair % 2 === 0 ? 'deactivate_user' : 'deactivate_technician', $person, $pair);
    }

    $lines = ParallelWorkers::run($tasks, bootSeconds: 14.0, script: __DIR__.'/../../Support/lifecycle-worker.php');

    expect($lines)->toHaveCount(36)->and(exceptions($lines))->toBe([], 'no 500: '.json_encode(exceptions($lines)));
    assertCoherentProfiles($this);
});
