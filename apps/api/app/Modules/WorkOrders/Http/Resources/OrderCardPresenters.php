<?php

namespace App\Modules\WorkOrders\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Modules\WorkOrders\Models\WorkOrderComment;
use App\Modules\WorkOrders\Models\WorkOrderMaterial;
use App\Support\Http\Instant;

/**
 * The comment, the attachment and the material as the contract writes them (WorkOrderComment, Attachment, Material). Each one reads the row that its
 * query made (with the name of the person) and builds the answer key by key, so a column that someone adds to the table cannot reach a response: the
 * key and the ETag of an attachment (BR-TEN-08) and the cost of a material for whoever has no `finance.view` (BR-PER-07) are not there to leave.
 */
final class OrderCardPresenters
{
    private function __construct(private readonly bool $seesFinance) {}

    public static function for(User $actor, PermissionChecker $permissions): self
    {
        return new self($permissions->allows($actor, 'finance.view'));
    }

    /** @return array<string, mixed> */
    public function comment(WorkOrderComment $comment): array
    {
        return [
            'id' => (string) $comment->getKey(),
            'body' => $comment->body,
            'visibility' => $comment->visibility,
            'author' => [
                'id' => $comment->author_user_id,
                'name' => (string) $comment->getAttribute('author_name'),
                'role_key' => (string) $comment->getAttribute('author_role_key'),
            ],
            'created_at' => Instant::format($comment->created_at),
        ];
    }

    /** @return array<string, mixed> */
    public function attachment(WorkOrderAttachment $attachment): array
    {
        return [
            'id' => (string) $attachment->getKey(),
            'original_filename' => $attachment->original_filename,
            'content_type' => $attachment->content_type,
            // The declared size until the verification measured the object (the contract: "após a verificação, o real")
            'size_bytes' => (int) ($attachment->verified_size_bytes ?? $attachment->declared_size_bytes),
            'status' => $attachment->status,
            'stage' => $attachment->stage(),
            'rejection_reason' => $attachment->rejection_reason,
            'visibility' => $attachment->visibility,
            'uploaded_by' => ['id' => $attachment->uploaded_by, 'name' => (string) $attachment->getAttribute('uploader_name')],
            'created_at' => Instant::format($attachment->created_at),
        ];
    }

    /** @return array<string, mixed> `unit_cost` and `line_cost` are omitted, not null, without `finance.view` */
    public function material(WorkOrderMaterial $material): array
    {
        $item = [
            'id' => (string) $material->getKey(),
            'description' => $material->description,
            'quantity' => (string) $material->quantity,
            'unit' => $material->unit,
        ];

        if ($this->seesFinance) {
            $item['unit_cost'] = $material->unit_cost === null ? null : (string) $material->unit_cost;
            $item['line_cost'] = $material->line_cost === null ? null : (string) $material->line_cost;
        }

        return [
            ...$item,
            'created_by' => ['id' => $material->created_by, 'name' => (string) $material->getAttribute('author_name')],
            'created_at' => Instant::format($material->created_at),
            'updated_at' => Instant::format($material->updated_at),
        ];
    }
}
