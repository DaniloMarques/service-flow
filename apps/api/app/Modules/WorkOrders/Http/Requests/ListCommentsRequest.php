<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\Listing\CursorRequest;

/** Query of `GET /work-orders/{id}/comments` (listWorkOrderComments): `cursor` and `limit`; the order (oldest first) is fixed. */
class ListCommentsRequest extends CursorRequest {}
