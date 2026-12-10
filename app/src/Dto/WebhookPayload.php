<?php

namespace App\Dto;

use App\Webhook\WebhookEventType;
use Symfony\Component\Validator\Constraints as Assert;

final class WebhookPayload
{
    #[Assert\NotBlank(message: 'L\'URL est obligatoire.')]
    #[Assert\Length(max: 500, maxMessage: 'L\'URL ne peut pas dépasser {{ limit }} caractères.')]
    public ?string $url = null;

    /** Types d'événements souhaités ; tous si absent. @var list<string>|null */
    #[Assert\Type('array', message: 'events doit être un tableau.')]
    #[Assert\Count(min: 1, max: 10, minMessage: 'events ne peut pas être vide.', maxMessage: 'events contient trop d\'éléments.')]
    #[Assert\Unique(message: 'events contient des doublons.')]
    #[Assert\All([new Assert\Choice(callback: [WebhookEventType::class, 'values'], message: 'Type d\'événement inconnu.')])]
    public ?array $events = null;
}
