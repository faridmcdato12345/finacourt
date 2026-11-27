<?php

namespace App\Enums;

enum OpenPlayStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Full = 'full';
    case Cancelled = 'cancelled';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
            self::Full => 'Full',
            self::Cancelled => 'Cancelled',
            self::Completed => 'Completed',
        };
    }
}
