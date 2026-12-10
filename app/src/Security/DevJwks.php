<?php

namespace App\Security;

use Jose\Component\Core\JWK;
use Jose\Component\Core\JWKSet;
use Jose\Component\KeyManagement\JWKFactory;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Paire de clés RS256 éphémère pour le développement, les tests et la CI.
 *
 * Notre API est un *resource server* : elle ne fait que vérifier les jetons, elle n'en émet jamais
 * (aucune route n'en délivre : une telle route survivrait en production). Cette classe fournit
 * uniquement la clé que `bin/console app:dev-jwt:print` utilise pour SIGNER des jetons de
 * démonstration, et que {@see JwtVerifier} utilise pour les VÉRIFIER côté serveur.
 *
 * La clé privée est générée au premier accès (get-or-create idempotent) et vit sous var/jwt/,
 * ignoré par git : elle n'est jamais commitée. En production, un vrai serveur d'autorisation
 * (ex. Keycloak) et sa JWKS publiée doivent remplacer ce mécanisme (voir docs/adr/0002).
 */
final class DevJwks
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/var/jwt')] private readonly string $directory,
    ) {
    }

    public function privateJwk(): JWK
    {
        $this->ensureGenerated();

        return JWK::createFromJson((string) file_get_contents($this->privatePath()));
    }

    public function publicJwks(): JWKSet
    {
        return new JWKSet([$this->privateJwk()->toPublic()]);
    }

    private function privatePath(): string
    {
        return $this->directory . '/dev-private.json';
    }

    private function ensureGenerated(): void
    {
        if (is_file($this->privatePath())) {
            return;
        }

        (new Filesystem())->mkdir($this->directory, 0700);

        // Verrou de fichier : deux processus (ex. Apache + une commande console) peuvent se disputer
        // la création au premier démarrage ; le premier arrivé écrit, les autres relisent la même clé.
        $lock = fopen($this->privatePath() . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Impossible de créer le verrou de la clé de développement.');
        }
        flock($lock, LOCK_EX);
        try {
            if (!is_file($this->privatePath())) {
                $jwk = JWKFactory::createRSAKey(2048, [
                    'alg' => 'RS256',
                    'use' => 'sig',
                    'kid' => bin2hex(random_bytes(4)),
                ]);
                file_put_contents($this->privatePath(), json_encode($jwk, JSON_THROW_ON_ERROR));
                chmod($this->privatePath(), 0600);
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
