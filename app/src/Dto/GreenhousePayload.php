<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class GreenhousePayload
{
    #[Assert\NotBlank(message: 'Le nom est obligatoire.')]
    #[Assert\Length(max: 120, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $name = null;
}
