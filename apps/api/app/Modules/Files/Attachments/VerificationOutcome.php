<?php

namespace App\Modules\Files\Attachments;

enum VerificationOutcome: string
{
    case Available = 'available';
    case Rejected = 'rejected';
    /** Nothing to do: the row is gone, not pending, or was decided by another run of the job. */
    case Skipped = 'skipped';
}
