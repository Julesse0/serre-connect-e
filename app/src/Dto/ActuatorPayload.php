<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class ActuatorPayload
{
    #[Assert\NotBlank(message: 'hardwareId est obligatoire.')]
    #[Assert\Length(max: 80, maxMessage: 'hardwareId ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $hardwareId = null;
}
