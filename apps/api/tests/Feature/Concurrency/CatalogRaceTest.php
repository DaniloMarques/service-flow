<?php

use App\Modules\Catalog\Actions\CreateServiceCategory;
use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Models\Technician;
use Tests\Support\Cleanup;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// The unique names of the catalog and the one profile per user under concurrency: real PHP processes, each with its own database
// connection, make the same change at the same instant. The unique indexes stand behind the checks of the Actions, and the lock of
// the category stands between the archive of a category and a service that is put in it.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

function catalogTask(object $test, array $task): array
{
    return ['company' => $test->a->id(), 'user' => (string) $test->a->owner->getKey(), ...$task];
}

function runCatalogWorkers(array $tasksPerProcess): array
{
    return ParallelWorkers::run($tasksPerProcess, script: __DIR__.'/../../Support/catalog-worker.php');
}

test('six requests for the same service name at the same instant, in different cases: one service, five 409, no 500', function (): void {
    $category = $this->a->run(fn () => (string) app(CreateServiceCategory::class)->handle(['name' => 'Climatização'])->getKey());
    $names = ['Limpeza', 'LIMPEZA', 'limpeza', 'Limpeza', 'lImPeZa', 'LIMPEZA'];

    $lines = runCatalogWorkers(array_map(fn (string $name): array => [catalogTask($this, ['type' => 'service', 'category' => $category, 'name' => $name])], $names));

    $ok = array_filter($lines, fn (array $line): bool => $line['ok']);
    expect($lines)->toHaveCount(6)->and($ok)->toHaveCount(1)->and(count(array_unique(array_column($lines, 'pid'))))->toBe(6)
        ->and(array_unique(array_column(array_filter($lines, fn (array $line): bool => ! $line['ok']), 'error')))->toBe(['service_name_taken']);
    $this->a->run(fn () => expect(Service::query()->count())->toBe(1));
});

test('six requests for the same category name at the same instant: one category, five 409, no 500', function (): void {
    $lines = runCatalogWorkers(array_map(fn (string $name): array => [catalogTask($this, ['type' => 'category', 'name' => $name])], ['Elétrica', 'ELÉTRICA', 'elétrica', 'Elétrica', 'Elétrica', 'ELÉTRICA']));

    $ok = array_filter($lines, fn (array $line): bool => $line['ok']);
    expect($lines)->toHaveCount(6)->and($ok)->toHaveCount(1)
        ->and(array_unique(array_column(array_filter($lines, fn (array $line): bool => ! $line['ok']), 'error')))->toBe(['service_category_name_taken']);
    $this->a->run(fn () => expect(ServiceCategory::query()->count())->toBe(1));
});

test('six requests for the profile of the same user at the same instant: one profile, five 409 technician_profile_exists, no 500', function (): void {
    $user = $this->a->run(function (): string {
        $user = User::factory()->create();
        CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']);

        return (string) $user->getKey();
    });

    $lines = runCatalogWorkers(array_fill(0, 6, [catalogTask($this, ['type' => 'technician', 'technician_user' => $user])]));

    $ok = array_filter($lines, fn (array $line): bool => $line['ok']);
    expect($lines)->toHaveCount(6)->and($ok)->toHaveCount(1)->and(count(array_unique(array_column($lines, 'pid'))))->toBe(6)
        ->and(array_unique(array_column(array_filter($lines, fn (array $line): bool => ! $line['ok']), 'error')))->toBe(['technician_profile_exists']);
    $this->a->run(fn () => expect(Technician::query()->count())->toBe(1));
});

test('archiving a category while services are put in it: never an archived category with an active service, whatever the order', function (): void {
    $violations = 0;
    foreach (range(1, 4) as $round) {
        $category = $this->a->run(fn () => (string) app(CreateServiceCategory::class)->handle(['name' => "Categoria $round"])->getKey());

        $tasks = [[catalogTask($this, ['type' => 'archive_category', 'category' => $category])]];
        foreach (range(1, 3) as $n) {
            $tasks[] = [catalogTask($this, ['type' => 'service', 'category' => $category, 'name' => "Serviço $round.$n"])];
        }
        $lines = runCatalogWorkers($tasks);

        expect(array_unique(array_column(array_filter($lines, fn (array $line): bool => ! $line['ok']), 'error')))->each->toBeIn(['service_category_has_active_services', 'validation_failed']);
        $this->a->run(function () use ($category, &$violations): void {
            $archived = ServiceCategory::withTrashed()->whereKey($category)->first()->trashed();
            $active = Service::query()->where('category_id', $category)->where('is_active', true)->count();
            if ($archived && $active > 0) {
                $violations++;
            }
        });
    }

    expect($violations)->toBe(0);
});
