<?php

namespace App\Security;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Resource server : vérifie un jeton Bearer JWT (signature RS256, exp, iss, aud via {@see JwtVerifier})
 * et place l'identité (`sub`), les droits (`roles`) et l'identité d'actionneur (`device_id`) dans le
 * contexte de la requête. La suite du code ne lit plus jamais l'identité ailleurs (ni dans le corps,
 * ni dans un paramètre de chemin).
 *
 * Toute exception de vérification (jeton malformé, signature invalide, algorithme refusé, jeton expiré,
 * mauvais émetteur ou mauvaise audience...) est traduite en 401 `application/problem+json`, jamais en 500.
 */
final class JwtAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(private readonly JwtVerifier $verifier) {}

    public function supports(Request $request): ?bool
    {
        return str_starts_with((string) $request->headers->get('Authorization'), 'Bearer ');
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $token = substr((string) $request->headers->get('Authorization'), 7);

        try {
            $claims = $this->verifier->verify($token);
        } catch (\Throwable $exception) {
            throw new AuthenticationException('Jeton Bearer invalide ou expiré.', previous: $exception);
        }

        $roles = is_array($claims['roles'] ?? null) ? array_values(array_filter($claims['roles'], 'is_string')) : [];
        $rawDeviceId = $claims['device_id'] ?? null;
        $deviceId = null;
        if ($rawDeviceId !== null) {
            if ((!is_int($rawDeviceId) && !is_string($rawDeviceId)) || preg_match('/^[1-9]\d*$/D', (string) $rawDeviceId) !== 1) {
                throw new AuthenticationException('Identité d’actionneur invalide.');
            }
            $deviceId = filter_var($rawDeviceId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($deviceId === false) {
                throw new AuthenticationException('Identité d’actionneur invalide.');
            }
        }
        if (in_array('ROLE_ACTIONNEUR', $roles, true) && $deviceId === null) {
            throw new AuthenticationException('Identité d’actionneur requise.');
        }

        return new SelfValidatingPassport(new UserBadge($claims['sub'], static fn (string $id) => new ApiUser($id, $roles, $deviceId)));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?JsonResponse { return null; }

    public function start(Request $request, ?AuthenticationException $authException = null): JsonResponse
    {
        return new JsonResponse(['type'=>'about:blank','title'=>'Unauthorized','status'=>401,'detail'=>'Un jeton Bearer valide est requis.','instance'=>$request->getPathInfo()], 401, ['Content-Type'=>'application/problem+json','WWW-Authenticate'=>'Bearer']);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): JsonResponse
    {
        return new JsonResponse(['type'=>'about:blank','title'=>'Unauthorized','status'=>401,'detail'=>'Jeton Bearer invalide ou expiré.','instance'=>$request->getPathInfo()], 401, ['Content-Type'=>'application/problem+json','WWW-Authenticate'=>'Bearer']);
    }
}
