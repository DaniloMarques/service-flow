<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;

/** Logout on this device (US-TEN-02): the other remembered devices stay signed in. */
final class SignOut
{
    public function __construct(private readonly SessionManager $sessions, private readonly AuthEvents $events) {}

    public function handle(Request $request, User $user): void
    {
        $companyId = $request->session()->get('active_company_id');
        $this->sessions->end($request);
        $this->events->log('auth.logout', $request, (string) $user->getKey(), is_string($companyId) ? $companyId : null);
    }
}
