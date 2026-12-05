<?php

namespace App\Tests\Security;

use App\Security\DevJwks;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;

/**
 * Fabrique des jetons de test, valides ou volontairement invalides, pour les tests d'intégration.
 * Les jetons "valides" sont signés avec la même clé de développement que celle que l'API vérifie
 * ({@see DevJwks}, lue depuis le conteneur de test) ; les jetons négatifs sont construits à la main
 * ici uniquement pour fabriquer une entrée mauvaise à soumettre — jamais pour la VÉRIFIER (cela reste
 * le rôle exclusif de `App\Security\JwtVerifier`, qui s'appuie sur `web-token/jwt-library`).
 */
trait JwtTestTokens
{
    private const ISSUER = 'https://auth.serre-connectee.test';
    private const AUDIENCE = 'api-serre-test';

    private function token(string $sub = 'integration-test', array $roles = ['ROLE_EXPLOITANT', 'ROLE_PASSERELLE'], int $ttl = 3600, ?int $deviceId = null): string
    {
        $claims = [
            'sub' => $sub,
            'roles' => $roles,
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'iat' => time(),
            'exp' => time() + $ttl,
        ];
        if ($deviceId !== null) {
            $claims['device_id'] = $deviceId;
        }
        return $this->sign($this->devJwk(), $claims);
    }

    private function expiredToken(string $sub = 'integration-test'): string
    {
        return $this->sign($this->devJwk(), [
            'sub' => $sub,
            'roles' => ['ROLE_EXPLOITANT'],
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'iat' => time() - 7200,
            'exp' => time() - 3600,
        ]);
    }

    private function wrongAudienceToken(string $sub = 'integration-test'): string
    {
        return $this->sign($this->devJwk(), [
            'sub' => $sub,
            'roles' => ['ROLE_EXPLOITANT'],
            'iss' => self::ISSUER,
            'aud' => 'une-autre-api',
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }

    private function wrongIssuerToken(string $sub = 'integration-test'): string
    {
        return $this->sign($this->devJwk(), [
            'sub' => $sub,
            'roles' => ['ROLE_EXPLOITANT'],
            'iss' => 'https://auth.attaquant.test',
            'aud' => self::AUDIENCE,
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }

    /** Signature valide, mais par une clé qui n'est pas dans la JWKS de confiance de l'API. */
    private function signedByAnotherKeyToken(string $sub = 'integration-test'): string
    {
        $foreignKey = JWKFactory::createRSAKey(2048, ['alg' => 'RS256', 'use' => 'sig']);

        return $this->sign($foreignKey, [
            'sub' => $sub,
            'roles' => ['ROLE_EXPLOITANT'],
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'iat' => time(),
            'exp' => time() + 3600,
        ]);
    }

    /** Jeton structurellement invalide : ni JSON, ni trois segments base64url. */
    private function malformedToken(): string
    {
        return 'abc';
    }

    /** `alg: none`, sans signature : vérifie que l'algorithme est imposé côté serveur, jamais lu dans le jeton. */
    private function noneAlgToken(string $sub = 'integration-test'): string
    {
        $base64url = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $header = $base64url(json_encode(['alg' => 'none', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = $base64url(json_encode([
            'sub' => $sub, 'roles' => ['ROLE_EXPLOITANT'],
            'iss' => self::ISSUER, 'aud' => self::AUDIENCE,
            'iat' => time(), 'exp' => time() + 3600,
        ], JSON_THROW_ON_ERROR));

        return $header . '.' . $payload . '.';
    }

    private function sign(\Jose\Component\Core\JWK $key, array $claims): string
    {
        $algorithmManager = new AlgorithmManager([new RS256()]);
        $jws = (new JWSBuilder($algorithmManager))
            ->create()
            ->withPayload(json_encode($claims, JSON_THROW_ON_ERROR))
            ->addSignature($key, ['alg' => 'RS256'])
            ->build();

        return (new CompactSerializer())->serialize($jws, 0);
    }

    private function devJwk(): \Jose\Component\Core\JWK
    {
        return static::getContainer()->get(DevJwks::class)->privateJwk();
    }
}
