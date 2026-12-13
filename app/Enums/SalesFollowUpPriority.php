<?php

namespace App\Enums;

enum SalesFollowUpPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
