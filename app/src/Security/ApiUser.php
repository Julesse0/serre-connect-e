<?php

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Identité authentifiée (revendications `sub`/`roles`/`device_id` du jeton), construite une fois par requête par
 * {@see JwtAuthenticator} puis résolue dans les contrôleurs via `#[CurrentUser]`. Un objet de valeur,
 * jamais un service : {@see Exclude} l'écarte du câblage automatique de services.yaml (sans quoi le
 * conteneur tenterait d'autowire son constructeur, dont les arguments scalaires n'ont pas de sens hors
 * du contexte d'une requête authentifiée).
 */
#[Exclude]
final class ApiUser implements UserInterface
{
    public function __construct(
        private readonly string $identifier,
        private readonly array $roles = [],
        private readonly ?int $deviceId = null,
    ) {}

    public function getUserIdentifier(): string { return $this->identifier; }

    public function getDeviceId(): ?int { return $this->deviceId; }

    public function getRoles(): array { return array_values(array_unique([...$this->roles, 'ROLE_API'])); }

    public function hasAnyRole(string ...$roles): bool
    {
        return array_intersect($roles, $this->getRoles()) !== [];
    }

    public function eraseCredentials(): void {}
}
