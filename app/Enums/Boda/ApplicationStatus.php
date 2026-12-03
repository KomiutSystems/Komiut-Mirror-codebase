<?php

declare(strict_types=1);

namespace App\Enums\Boda;

enum ApplicationStatus: string
{
    case Draft = 'draft';
    case UnderReview = 'under_review';
    case NeedsFix = 'needs_fix';
    case Approved = 'approved';
    case Rejected = 'rejected';

    /** The applicant may change plate, colour and the core photos. */
    public function applicantEditable(): bool
    {
        return $this === self::Draft || $this === self::NeedsFix;
    }

    public function isDecided(): bool
    {
        return $this === self::Approved || $this === self::Rejected;
    }
}
