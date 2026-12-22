<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// Reactivating a user follows the same hierarchy as deactivating one (BR-USR-03, BR-PER-10). The Administrator
// handles Dispatchers and Technicians only: a deactivated Administrator stays so when another Administrator asks to bring him back.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->admin = SignedIn::as($this, $this->a, 'administrator');
    $this->other = $this->a->run(function () {
        $user = User::factory()->create();
        CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'administrator']);

        return $user;
    });
    $this->owner->post("/api/v1/users/{$this->other->getKey()}/deactivate")->assertOk();
});

function linkStatus(object $test, string $userId): string
{
    return $test->a->run(fn () => CompanyUser::query()->where('user_id', $userId)->value('status'));
}

test('the Administrator cannot reactivate a deactivated Administrator (403 role_hierarchy_violation) and the link stays inactive; the Owner can', function (): void {
    $id = (string) $this->other->getKey();

    $denied = $this->admin->post("/api/v1/users/$id/reactivate");

    $denied->assertForbidden()->assertJsonPath('code', 'role_hierarchy_violation');
    OpenApiContract::assertOperation($denied, 'reactivateUser', 403);
    expect(linkStatus($this, $id))->toBe('inactive');

    $this->owner->post("/api/v1/users/$id/reactivate")->assertOk();
    expect(linkStatus($this, $id))->toBe('active');
});

test('the Administrator reactivates a Dispatcher and a Technician', function (string $role): void {
    $member = $this->a->addMember($role);
    $this->owner->post("/api/v1/users/{$member->getKey()}/deactivate")->assertOk();

    $this->admin->post("/api/v1/users/{$member->getKey()}/reactivate")->assertOk();

    expect(linkStatus($this, (string) $member->getKey()))->toBe('active');
})->with(['dispatcher', 'technician']);
