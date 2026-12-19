<?php

namespace App\Modules\Files\Attachments;

/** The values allowed by work_order_attachments.rejection_reason (data-model.md 7.22). */
enum RejectionReason: string
{
    case InvalidType = 'invalid_type';
    case SizeMismatch = 'size_mismatch';
    case TooLarge = 'too_large';
    case SignatureMismatch = 'signature_mismatch';
}
