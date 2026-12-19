<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Public signup (FLW-01, US-TEN-01): the atomic RegisterCompany action, then the Owner is signed in with the new
 * company active (the session id and CSRF token are regenerated). Returns the account and the company id.
 */
final class SignUpCompany
{
    public function __construct(
        private readonly RegisterCompany $register,
        private readonly SessionManager $sessions,
        private readonly TenantContext $tenant,
        private readonly AuthEvents $events,
    ) {}

    /**
     * @param  array{company_name: string, name: string, email: string, password: string}  $data
     * @return array{0: User, 1: string} the owner account and the company id
     */
    public function handle(Request $request, array $data): array
    {
        try {
            $company = $this->register->handle(
                ['name' => $data['company_name']],
                ['name' => $data['name'], 'email' => $data['email'], 'password' => $data['password']],
            );
            $owner = User::query()->where('email', mb_strtolower(trim($data['email'])))->firstOrFail();
        } catch (UniqueConstraintViolationException) {
            // Two signups with the same address at the same moment: the second one loses at the unique index
            throw ValidationException::withMessages(['email' => ['email_taken']]);
        } finally {
            // RegisterCompany leaves the new tenant active in the database session: never keep it.
            $this->tenant->clear();
        }

        $this->sessions->start($request, $owner, (string) $company->getKey(), remember: false);
        $this->events->log('auth.company.registered', $request, $owner->getKey(), (string) $company->getKey());

        return [$owner, (string) $company->getKey()];
    }
}
