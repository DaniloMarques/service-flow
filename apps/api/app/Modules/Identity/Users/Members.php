<?php

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Models\CompanyUser;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use App\Support\Http\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * The members of the active company: their links with the name and e-mail of the account, the one join that may read `users`
 * for a list (multi-tenancy.md 3.4). The tenant scope of CompanyUser fixes the company, so the account of another company, or
 * an e-mail that exists only there, is not found (ISO-66, BR-USR-11).
 */
final class Members
{
    public function __construct(private readonly TechnicianLifecycle $technicians) {}

    /** @return Builder<CompanyUser> */
    public function query(): Builder
    {
        return CompanyUser::query()
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->select('company_user.*', 'users.name as member_name', 'users.email as member_email');
    }

    /**
     * The list of SCR-20 and of the technician selector: filters of the contract, ordered by the requested fields.
     *
     * @param  array<string, mixed>  $filters  validated: search, role, status (default active), has_technician_profile
     * @return Builder<CompanyUser>
     */
    public function filtered(array $filters, PageQuery $page): Builder
    {
        $query = $this->query();

        $status = (string) ($filters['status'] ?? 'active');
        if ($status !== 'all') {
            $query->where('company_user.status', $status);
        }
        if (isset($filters['role'])) {
            $query->where('company_user.role_key', $filters['role']);
        }
        if (isset($filters['search']) && $filters['search'] !== '') {
            $like = '%'.addcslashes((string) $filters['search'], '\\%_').'%';
            $query->where(fn (Builder $q) => $q->where('users.name', 'ilike', $like)->orWhere('users.email', 'ilike', $like));
        }
        if (isset($filters['has_technician_profile'])) {
            $this->technicians->restrictToProfiles($query, filter_var($filters['has_technician_profile'], FILTER_VALIDATE_BOOLEAN));
        }

        Sorting::apply($query, $page->sorts, [
            'name' => 'users.name',
            'email' => 'users.email',
            'joined_at' => 'company_user.joined_at',
        ], 'users.id');

        return $query;
    }

    /** The same member with the row of the link locked (inside a transaction): the first lock of the order link, then profile. @throws ProblemException 404 */
    public function lock(string $userId): CompanyUser
    {
        $member = Str::isUuid($userId) ? $this->query()->where('company_user.user_id', $userId)->lock('for update of company_user')->first() : null;

        return $member ?? throw new ProblemException('not_found');
    }

    /** @throws ProblemException 404 when the id is not a member of this company (or not an id at all) */
    public function find(string $userId): CompanyUser
    {
        $member = Str::isUuid($userId) ? $this->query()->where('company_user.user_id', $userId)->first() : null;

        return $member ?? throw new ProblemException('not_found');
    }
}
