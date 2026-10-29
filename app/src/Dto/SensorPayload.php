<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class SensorPayload
{
    #[Assert\NotBlank(message: 'Le type est obligatoire.')]
    #[Assert\Choice(choices: ['air_temperature', 'air_humidity', 'soil_humidity'], message: 'Le type de capteur est invalide.')]
    public ?string $type = null;

    #[Assert\NotBlank(message: 'hardwareId est obligatoire.')]
    #[Assert\Length(max: 80, maxMessage: 'hardwareId ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $hardwareId = null;
}
