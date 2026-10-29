<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final class IrrigationStatusPayload
{
    #[Assert\NotBlank(message: 'status est obligatoire.')]
    #[Assert\Choice(choices: ['running', 'done', 'failed'], message: 'Le statut demandé est invalide.')]
    public ?string $status = null;
}
