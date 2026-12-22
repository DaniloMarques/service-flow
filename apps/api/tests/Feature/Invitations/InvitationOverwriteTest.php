<?php

use App\Modules\Identity\Models\Invitation;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// BR-USR-03, BR-PER-10: inviting an e-mail that has a pending invitation reuses the row, so it needs the same authority as
// resending or revoking that invitation: the Administrator cannot rewrite the invitation of an Administrator that the Owner made.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    Queue::fake();
    $this->a = Tenants::create('Empresa A');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->admin = SignedIn::as($this, $this->a, 'administrator');
});

function pending(object $test): Invitation
{
    return $test->a->run(fn () => Invitation::query()->whereNull('accepted_at')->sole());
}

test('the Administrator cannot overwrite the pending invitation of an Administrator made by the Owner (403), and nothing of it changes', function (): void {
    $this->owner->post('/api/v1/invitations', ['email' => 'r1.adm@example.test', 'role_key' => 'administrator'])->assertCreated();
    $before = pending($this);
    expect(Queue::pushed(SendInvitationEmail::class))->toHaveCount(1);

    $denied = $this->admin->post('/api/v1/invitations', ['email' => 'r1.adm@example.test', 'role_key' => 'technician']);

    $denied->assertForbidden()->assertJsonPath('code', 'invitation_role_not_allowed');
    OpenApiContract::assertOperation($denied, 'createInvitation', 403);
    $after = pending($this);
    expect($after->role_key)->toBe('administrator')->and($after->token_hash)->toBe($before->token_hash)->and((string) $after->created_by)->toBe((string) $this->a->owner->getKey())
        ->and($after->expires_at->equalTo($before->expires_at))->toBeTrue()
        ->and(Queue::pushed(SendInvitationEmail::class))->toHaveCount(1);

    // inviting the same person for the same role is no way round it either
    $this->admin->post('/api/v1/invitations', ['email' => 'r1.adm@example.test', 'role_key' => 'administrator'])->assertForbidden();
    expect(pending($this)->token_hash)->toBe($before->token_hash);
});

test('the Owner reuses the invitation of an Administrator, and the Administrator reuses one of a technician and becomes the one who invited', function (): void {
    $this->owner->post('/api/v1/invitations', ['email' => 'dois@example.test', 'role_key' => 'technician'])->assertCreated();
    $first = pending($this);
    expect((string) $first->created_by)->toBe((string) $this->a->owner->getKey());

    $this->admin->post('/api/v1/invitations', ['email' => 'dois@example.test', 'role_key' => 'dispatcher'])->assertCreated();
    $second = pending($this);

    expect((string) $second->getKey())->toBe((string) $first->getKey())->and($second->role_key)->toBe('dispatcher')->and($second->token_hash)->not->toBe($first->token_hash)
        ->and((string) $second->created_by)->toBe((string) $this->a->members['administrator']->getKey());

    // the Owner may rewrite what the Administrator wrote, even to Administrator
    $this->owner->post('/api/v1/invitations', ['email' => 'dois@example.test', 'role_key' => 'administrator'])->assertCreated();
    expect(pending($this)->role_key)->toBe('administrator')->and((string) pending($this)->created_by)->toBe((string) $this->a->owner->getKey());
});
