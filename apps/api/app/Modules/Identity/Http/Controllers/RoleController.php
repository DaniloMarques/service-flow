<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Rbac\RoleCatalog;
use App\Support\Http\Listing\PagedResponse;
use App\Support\Http\Listing\PageQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The two bounded collections of the matrix (at most 100 items, no pagination parameters): the catalog of permissions and the
 * five roles. They answer in the envelope of a list with a single page.
 */
class RoleController extends Controller
{
    public function permissions(Request $request, RoleCatalog $catalog): JsonResponse
    {
        return PagedResponse::make($catalog->permissions(), new PageQuery(1, 100, []), fn ($permission): array => $catalog->permissionItem($permission), $request);
    }

    public function roles(Request $request, RoleCatalog $catalog): JsonResponse
    {
        return PagedResponse::make($catalog->roles(), new PageQuery(1, 100, []), fn ($role): array => $catalog->roleItem($role), $request);
    }
}
