<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use App\Modules\Workforce\Models\Technician;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Browser;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// BR-TEC-01: an active technician profile belongs only to an active link with the role `technician`.
// A dispatcher who used to be a technician keeps an inactive profile that no path brings back: not the reactivation of the
// technician, not the one of the user, not the archive (which must not take his login), and the orders of a profile block by the
// profile and not by the role. A former technician invited again as a technician gets the profile back at the acceptance.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    Queue::fake();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->tec = $this->a->addMember('technician');
    $this->userId = (string) $this->tec->getKey();
    $this->profile = (string) $this->owner->post('/api/v1/technicians', ['user_id' => $this->userId, 'specialties' => ['Split']])->json('data.id');
});

/** The link and the profile of the user as the database holds them. */
function profileState(object $test): array
{
    return $test->a->run(function () use ($test): array {
        $link = CompanyUser::query()->where('user_id', $test->userId)->sole();
        $profile = Technician::withTrashed()->findOrFail($test->profile);

        return ['role' => $link->role_key, 'link' => $link->status, 'active' => (bool) $profile->is_active, 'archived' => $profile->trashed()];
    });
}

/** The profile has `$count` orders to work on (real orders). */
function ordersOf(object $test, int $count = 1): void
{
    Orders::assignedTo($test->a, $test->profile, $count);
}

test('a dispatcher who was a technician cannot get the profile back by reactivating the technician (409), with the link active or inactive', function (): void {
    $this->owner->put("/api/v1/users/$this->userId/role", ['role_key' => 'dispatcher'])->assertOk();
    expect(profileState($this))->toBe(['role' => 'dispatcher', 'link' => 'active', 'active' => false, 'archived' => false]);

    $blocked = $this->owner->post("/api/v1/technicians/$this->profile/reactivate");
    $blocked->assertStatus(409)->assertJsonPath('code', 'technician_role_mismatch');
    OpenApiContract::assertOperation($blocked, 'reactivateTechnician', 409);
    expect(profileState($this))->toBe(['role' => 'dispatcher', 'link' => 'active', 'active' => false, 'archived' => false])
        ->and($this->owner->get('/api/v1/technicians')->json('data'))->toBe([]);

    // the same with the login deactivated: the answer is the same and the login is not brought back by the failed attempt
    $this->owner->post("/api/v1/users/$this->userId/deactivate")->assertOk();
    $this->owner->post("/api/v1/technicians/$this->profile/reactivate")->assertStatus(409)->assertJsonPath('code', 'technician_role_mismatch');
    expect(profileState($this))->toBe(['role' => 'dispatcher', 'link' => 'inactive', 'active' => false, 'archived' => false]);
});

test('deactivating and reactivating the user who was a technician leaves the profile inactive; as a technician again, the technician is reactivated on purpose', function (): void {
    $this->owner->put("/api/v1/users/$this->userId/role", ['role_key' => 'dispatcher'])->assertOk();
    $this->owner->post("/api/v1/users/$this->userId/deactivate")->assertOk();
    $this->owner->post("/api/v1/users/$this->userId/reactivate")->assertOk();

    expect(profileState($this))->toBe(['role' => 'dispatcher', 'link' => 'active', 'active' => false, 'archived' => false])
        ->and($this->owner->get('/api/v1/technicians')->json('data'))->toBe([])
        ->and($this->owner->get('/api/v1/technicians?status=inactive')->json('data.0.id'))->toBe($this->profile);

    // back to the technician role: the profile does not come back by itself, the reactivation of the technician does it
    $this->owner->put("/api/v1/users/$this->userId/role", ['role_key' => 'technician'])->assertOk();
    expect(profileState($this)['active'])->toBeFalse();
    $this->owner->post("/api/v1/technicians/$this->profile/reactivate")->assertOk()->assertJsonPath('data.is_active', true);
    expect(profileState($this))->toBe(['role' => 'technician', 'link' => 'active', 'active' => true, 'archived' => false]);
});

test('archiving the profile of a dispatcher who was a technician archives the profile and leaves his login alone', function (): void {
    $browser = new Browser($this);
    $this->owner->put("/api/v1/users/$this->userId/role", ['role_key' => 'dispatcher'])->assertOk();
    $browser->login($this->tec->email, SignedIn::MEMBER_PASSWORD)->assertOk();

    $this->owner->post("/api/v1/technicians/$this->profile/archive")->assertNoContent();

    expect(profileState($this))->toBe(['role' => 'dispatcher', 'link' => 'active', 'active' => false, 'archived' => true]);
    $browser->get('/api/v1/auth/me')->assertOk();
    $this->a->run(fn () => expect(AuditLog::query()->where('event_type', 'user.deactivated')->count())->toBe(0)->and(AuditLog::query()->where('event_type', 'technician.archived')->count())->toBe(1));
});

test('the orders block by the profile and not by the role: a profile with orders stops the deactivation of a user who is not a technician (409)', function (): void {
    // a state the role change no longer produces, but that the database allows: an active profile on a dispatcher
    $this->a->run(function (): void {
        CompanyUser::query()->where('user_id', $this->userId)->update(['role_key' => 'dispatcher']);
    });
    ordersOf($this, 2);

    $blocked = $this->owner->post("/api/v1/users/$this->userId/deactivate");
    $blocked->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders')->assertJsonPath('blocking_orders_total', 2);
    OpenApiContract::assertOperation($blocked, 'deactivateUser', 409);
    expect(profileState($this)['link'])->toBe('active')->and(profileState($this)['active'])->toBeTrue();

    Flow::end($this->a);
    $this->owner->post("/api/v1/users/$this->userId/deactivate")->assertOk();
    expect(profileState($this)['active'])->toBeFalse();
});

test('archiving and deactivating a profile with orders is a 409 whatever the role of the user', function (): void {
    $this->a->run(function (): void {
        CompanyUser::query()->where('user_id', $this->userId)->update(['role_key' => 'dispatcher']);
    });
    ordersOf($this);

    $this->owner->post("/api/v1/technicians/$this->profile/archive")->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders');
    $this->owner->post("/api/v1/technicians/$this->profile/deactivate")->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders');
    expect(profileState($this))->toBe(['role' => 'dispatcher', 'link' => 'active', 'active' => true, 'archived' => false]);
});

test('reactivating a user who is not a technician never touches an active technician elsewhere: the one with the role still comes back', function (): void {
    $this->owner->post("/api/v1/users/$this->userId/deactivate")->assertOk();
    $this->owner->post("/api/v1/users/$this->userId/reactivate")->assertOk();

    expect(profileState($this))->toBe(['role' => 'technician', 'link' => 'active', 'active' => true, 'archived' => false]);
});

test('a former technician invited again as a technician gets the profile back at the acceptance; as a dispatcher he does not', function (): void {
    $this->owner->post("/api/v1/users/$this->userId/deactivate")->assertOk();
    expect(profileState($this)['active'])->toBeFalse();

    $guest = new Browser($this);
    $this->owner->post('/api/v1/invitations', ['email' => $this->tec->email, 'role_key' => 'technician'])->assertCreated();
    $token = Queue::pushed(SendInvitationEmail::class)->last()->email->token;
    $guest->csrf();
    $guest->post("/api/v1/invitations/$token/accept", ['password' => SignedIn::MEMBER_PASSWORD])->assertOk();

    expect(profileState($this))->toBe(['role' => 'technician', 'link' => 'active', 'active' => true, 'archived' => false])
        ->and($this->owner->get('/api/v1/technicians')->json('data.0.id'))->toBe($this->profile);

    // the same person, deactivated and invited as a dispatcher: the profile stays inactive
    $this->owner->post("/api/v1/users/$this->userId/deactivate")->assertOk();
    $this->owner->post('/api/v1/invitations', ['email' => $this->tec->email, 'role_key' => 'dispatcher'])->assertCreated();
    $token = Queue::pushed(SendInvitationEmail::class)->last()->email->token;
    $other = new Browser($this);
    $other->csrf();
    $other->post("/api/v1/invitations/$token/accept", ['password' => SignedIn::MEMBER_PASSWORD])->assertOk();
    expect(profileState($this))->toBe(['role' => 'dispatcher', 'link' => 'active', 'active' => false, 'archived' => false]);
});

test('an archived profile is not brought back by the acceptance of a new invitation', function (): void {
    $this->owner->post("/api/v1/technicians/$this->profile/archive")->assertNoContent();
    $this->owner->post('/api/v1/invitations', ['email' => $this->tec->email, 'role_key' => 'technician'])->assertCreated();
    $token = Queue::pushed(SendInvitationEmail::class)->last()->email->token;
    $guest = new Browser($this);
    $guest->csrf();
    $guest->post("/api/v1/invitations/$token/accept", ['password' => SignedIn::MEMBER_PASSWORD])->assertOk();

    expect(profileState($this))->toBe(['role' => 'technician', 'link' => 'active', 'active' => false, 'archived' => true]);
});
