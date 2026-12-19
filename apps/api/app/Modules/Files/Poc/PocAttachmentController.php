<?php

namespace App\Modules\Files\Poc;

use App\Modules\Files\Delivery\AttachmentDelivery;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Support\Http\ProblemException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * PROOF ONLY: the shape of the real download endpoint of MVP (`GET /work-orders/{id}/attachments/{id}/content`)
 * over the test table. The visibility rule is the one of BR-PER-04 for `work_orders.view`: a role with scope "own" (the
 * technician) only sees what is assigned to them, every other role sees the whole company. The row lookup is scoped by
 * the tenant (row level security); an attachment outside the visibility is a 404, like one that does not exist.
 */
final class PocAttachmentController
{
    public function content(Request $request, string $attachment, PocAttachmentRepository $attachments, PermissionChecker $permissions, AttachmentDelivery $delivery): Response
    {
        $user = $request->user();
        $record = Str::isUuid($attachment) ? $attachments->find($attachment) : null;

        if (! $user instanceof User || $record === null) {
            throw new ProblemException('not_found');
        }

        if ($permissions->scope($user, 'work_orders.view') === 'own' && $attachments->assignedUserId($record->id) !== $user->getKey()) {
            throw new ProblemException('not_found');
        }

        return $delivery->response($record);
    }
}
