<?php

namespace Tests\Support;

use Illuminate\Foundation\Testing\TestCase;

/** A browser that is signed in, through the real login, as the owner or as a member of the given role of a test company. */
final class SignedIn
{
    public const OWNER_PASSWORD = 'fictitious-password-123';

    /** The password of a member made by the user factory. */
    public const MEMBER_PASSWORD = 'password';

    public static function as(TestCase $test, Tenant $tenant, string $role): Browser
    {
        $user = $role === 'owner' ? $tenant->owner : $tenant->addMember($role);
        $browser = new Browser($test);
        $browser->login($user->email, $role === 'owner' ? self::OWNER_PASSWORD : self::MEMBER_PASSWORD)->assertOk();

        return $browser;
    }
}
