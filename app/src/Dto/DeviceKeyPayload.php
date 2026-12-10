<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class DeviceKeyPayload
{
    #[Assert\NotBlank(message: 'Le libellé est obligatoire.')]
    #[Assert\Length(max: 80, maxMessage: 'Le libellé ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $label = null;
}
