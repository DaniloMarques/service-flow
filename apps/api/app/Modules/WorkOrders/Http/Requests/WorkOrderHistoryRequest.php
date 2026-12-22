<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\Listing\CursorRequest;

/** Query of `GET /work-orders/{id}/history` (listWorkOrderHistory): `cursor` and `limit`, nothing else; the order of the timeline is fixed. */
class WorkOrderHistoryRequest extends CursorRequest {}
