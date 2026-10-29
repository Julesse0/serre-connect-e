<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class HumiditySetpointPayload
{
    #[Assert\NotNull(message: 'value est obligatoire.')]
    #[Assert\Type(type: ['integer', 'float'], message: 'value doit être un nombre.')]
    #[Assert\Range(min: 0, max: 100, notInRangeMessage: 'value doit être compris entre {{ min }} et {{ max }}.')]
    public mixed $value = null;
}
