<?php

namespace App\Enums;

enum OpenPlaySkillLevel: string
{
    case Any = 'any';
    case Beginner = 'beginner';
    case BeginnerIntermediate = 'beginner_intermediate';
    case Intermediate = 'intermediate';
    case IntermediateAdvanced = 'intermediate_advanced';
    case Advanced = 'advanced';

    public function label(): string
    {
        return match ($this) {
            self::Any => 'Any skill level',
            self::Beginner => 'Beginner',
            self::BeginnerIntermediate => 'Beginner–Intermediate',
            self::Intermediate => 'Intermediate',
            self::IntermediateAdvanced => 'Intermediate–Advanced',
            self::Advanced => 'Advanced',
        };
    }
}
