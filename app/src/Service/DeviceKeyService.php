<?php

namespace App\Service;

use App\Entity\DeviceApiKey;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Clés d'API des devices (S12). Une clé est un secret à haute entropie (256 bits aléatoires) : une
 * empreinte SHA-256 suffit à la stocker, sans sel ni hachage lent (qui protègent des mots de passe
 * choisis par des humains). La clé en clair n'est renvoyée qu'une fois, à la création.
 */
final class DeviceKeyService
{
    public const MAX_ACTIVE_PER_GREENHOUSE = 50;

    private const FORMAT = '/^dev_[0-9a-f]{8}_[A-Za-z0-9_-]{43}$/D';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GreenhouseService $greenhouses,
    ) {}

    /** @return array{0: DeviceApiKey, 1: string} la clé enregistrée et la clé en clair (à ne jamais journaliser) */
    public function create(int $greenhouseId, string $ownerId, string $label): array
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        $active = $this->em->getRepository(DeviceApiKey::class)->count(['greenhouse' => $greenhouse, 'revokedAt' => null]);
        if ($active >= self::MAX_ACTIVE_PER_GREENHOUSE) {
            throw new \DomainException('Une serre ne peut pas avoir plus de '.self::MAX_ACTIVE_PER_GREENHOUSE.' clés actives ; révoquez-en une.');
        }

        $prefix = bin2hex(random_bytes(4));
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $plain = sprintf('dev_%s_%s', $prefix, $secret);

        $key = new DeviceApiKey($greenhouse, trim($label), $prefix, self::hash($plain));
        $this->em->persist($key);
        $this->em->flush();

        return [$key, $plain];
    }

    /** @return array{items: list<DeviceApiKey>, page: int, limit: int, total: int} */
    public function list(int $greenhouseId, string $ownerId, mixed $rawPage, mixed $rawLimit): array
    {
        $greenhouse = $this->greenhouses->get($greenhouseId, $ownerId);
        [$page, $limit] = Pagination::parse($rawPage, $rawLimit);
        $repo = $this->em->getRepository(DeviceApiKey::class);
        $criteria = ['greenhouse' => $greenhouse];

        return Pagination::data($repo->findBy($criteria, ['id' => 'ASC'], $limit, ($page - 1) * $limit), $page, $limit, $repo->count($criteria));
    }

    /** Révoque une clé (idempotent) : elle est refusée dès la requête suivante. */
    public function revoke(int $greenhouseId, string $ownerId, int $keyId): void
    {
        $key = $this->em->getRepository(DeviceApiKey::class)->findOneBy([
            'id' => $keyId,
            'greenhouse' => $this->greenhouses->get($greenhouseId, $ownerId),
        ]);
        if ($key === null) {
            throw new NotFoundHttpException('Clé introuvable dans cette serre.');
        }
        $key->revoke();
        $this->em->flush();
    }

    /** Retrouve la clé active correspondant à la valeur présentée, ou null (format invalide, inconnue ou révoquée). */
    public function authenticate(string $plain): ?DeviceApiKey
    {
        if (preg_match(self::FORMAT, $plain) !== 1) {
            return null;
        }
        $key = $this->em->getRepository(DeviceApiKey::class)->findOneBy(['keyHash' => self::hash($plain)]);

        return $key !== null && !$key->isRevoked() ? $key : null;
    }

    private static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
