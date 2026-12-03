<?php

declare(strict_types=1);

namespace App\Enums\Boda;

/** One application item as the reviewer sees it. updated = re-sent after a fix. */
enum ItemState: string
{
    case Missing = 'missing';
    case InReview = 'in_review';
    case Ok = 'ok';
    case Fix = 'fix';
    case Updated = 'updated';
}
