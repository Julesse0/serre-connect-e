<?php

namespace App\Security;

use Symfony\Component\Security\Core\User\UserInterface;

final class ApiUser implements UserInterface
{
    public function __construct(private readonly string $identifier, private readonly array $roles = ['ROLE_API']) {}
    public function getUserIdentifier(): string { return $this->identifier; }
    public function getRoles(): array { return array_values(array_unique([...$this->roles, 'ROLE_API'])); }
    public function eraseCredentials(): void {}
}
