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
        private readonly ?int $apiKeyId = null,
        private readonly ?int $greenhouseId = null,
    ) {}

    public function getUserIdentifier(): string { return $this->identifier; }

    public function getDeviceId(): ?int { return $this->deviceId; }

    /** Identifiant de la clé d'API de device ayant authentifié la requête (null pour un jeton JWT). */
    public function getApiKeyId(): ?int { return $this->apiKeyId; }

    /** Serre à laquelle l'identité est bornée (clé d'API de device) ; null pour un jeton JWT, borné par `sub`. */
    public function getGreenhouseId(): ?int { return $this->greenhouseId; }

    public function getRoles(): array { return array_values(array_unique([...$this->roles, 'ROLE_API'])); }

    public function hasAnyRole(string ...$roles): bool
    {
        return array_intersect($roles, $this->getRoles()) !== [];
    }

    public function eraseCredentials(): void {}
}
