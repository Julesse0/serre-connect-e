<?php

namespace App\Security;

use App\Service\DeviceKeyService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authentifie un device par sa clé d'API (en-tête `X-Api-Key`, S12). L'identité produite est celle de
 * la passerelle d'UNE serre : rôle `ROLE_PASSERELLE` seulement (ingestion des mesures) et serre imposée
 * par la clé, jamais par le chemin ou le corps de la requête.
 *
 * Une clé inconnue, mal formée ou révoquée est un 401 `application/problem+json`.
 */
final class ApiKeyAuthenticator extends AbstractAuthenticator
{
    public const HEADER = 'X-Api-Key';

    public function __construct(private readonly DeviceKeyService $keys) {}

    public function supports(Request $request): ?bool
    {
        // Un jeton Bearer, s'il est présent, relève de JwtAuthenticator.
        return $request->headers->has(self::HEADER) && !str_starts_with((string) $request->headers->get('Authorization'), 'Bearer ');
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $key = $this->keys->authenticate((string) $request->headers->get(self::HEADER));
        if ($key === null) {
            throw new AuthenticationException('Clé d\'API invalide ou révoquée.');
        }

        $greenhouse = $key->getGreenhouse();
        $keyId = (int) $key->getId();

        return new SelfValidatingPassport(new UserBadge(
            $greenhouse->getOwnerId(),
            static fn (string $ownerId) => new ApiUser($ownerId, ['ROLE_PASSERELLE'], null, $keyId, (int) $greenhouse->getId()),
        ));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?JsonResponse { return null; }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): JsonResponse
    {
        return new JsonResponse(
            ['type' => 'about:blank', 'title' => 'Unauthorized', 'status' => 401, 'detail' => 'Clé d\'API invalide ou révoquée.', 'instance' => $request->getPathInfo()],
            401,
            ['Content-Type' => 'application/problem+json', 'WWW-Authenticate' => 'ApiKey'],
        );
    }
}
