<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Index(name: 'idx_greenhouse_owner', columns: ['owner_id'])]
class Greenhouse
{
    #[ORM\Id, ORM\GeneratedValue, ORM\Column]
    private ?int $id = null;

    public function __construct(
        /** Identité (revendication `sub` du jeton) du maraîcher propriétaire. Sert au contrôle d'accès objet (BOLA, API1). */
        #[ORM\Column(length: 190)]
        private string $ownerId,
        #[ORM\Column(length: 120)]
        private string $name,
    ) {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwnerId(): string
    {
        return $this->ownerId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function rename(string $name): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) { throw new \InvalidArgumentException('Le nom doit contenir entre 1 et 120 caractères.'); }
        $this->name = $name;
    }
}
