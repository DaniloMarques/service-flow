<?php

namespace App\Modules\Workforce\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Models\Technician;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use Illuminate\Database\Eloquent\Builder;

/**
 * The list of SCR-18 and of the assignment selector (US-TEC-04). Default: the active profiles that are not archived. `status`
 * filters the profiles that are not archived; `include_archived` adds the archived ones, whatever the status. A Technician (scope
 * `own`) gets at most the profile of his own user. The name is the user's, so the search joins `users` (a few dozen rows per company,
 * data-model.md 7.16: no trigram index).
 */
final class TechnicianListing
{
    public function __construct(private readonly TechnicianLookup $lookup) {}

    /**
     * @param  array<string, mixed>  $filters  validated: search, status, include_archived
     * @return Builder<Technician>
     */
    public function filtered(array $filters, PageQuery $page, User $actor): Builder
    {
        $query = $this->lookup->base();

        $status = (string) ($filters['status'] ?? 'active');
        $archived = filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $query->where(function (Builder $q) use ($status, $archived): void {
            $q->where(function (Builder $live) use ($status): void {
                $live->whereNull('technicians.deleted_at');
                if ($status !== 'all') {
                    $live->where('technicians.is_active', $status === 'active');
                }
            });
            if ($archived) {
                $q->orWhereNotNull('technicians.deleted_at');
            }
        });

        $own = $this->lookup->ownUserId($actor);
        if ($own !== null) {
            $query->where('technicians.user_id', $own);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $query->where('users.name', 'ilike', '%'.addcslashes(trim((string) $filters['search']), '\\%_').'%');
        }

        Sorting::apply($query, $page->sorts, ['name' => 'users.name', 'created_at' => 'technicians.created_at'], 'technicians.id');

        return $query;
    }
}
