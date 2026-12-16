<?php

namespace App\Enums;

enum ProbationStatus: string
{
    case NotApplicable = 'not_applicable';
    case OnProbation = 'on_probation';
    case Extended = 'extended';
    case Confirmed = 'confirmed';

    public function label(): string
    {
        return match ($this) {
            self::NotApplicable => 'Not applicable',
            self::OnProbation => 'On probation',
            default => $this->name,
        };
    }
}
