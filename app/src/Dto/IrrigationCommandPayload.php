<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class IrrigationCommandPayload
{
    #[Assert\NotNull(message: 'durationSeconds est obligatoire.')]
    #[Assert\Type(type: ['integer', 'float'], message: 'durationSeconds doit être un entier.')]
    #[Assert\DivisibleBy(value: 1, message: 'durationSeconds doit être un entier.')]
    #[Assert\Range(min: 1, max: 3600, notInRangeMessage: 'durationSeconds doit être compris entre {{ min }} et {{ max }}.')]
    public mixed $durationSeconds = null;
}
