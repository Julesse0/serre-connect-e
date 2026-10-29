<?php

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class JwtAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public function __construct(#[Autowire('%env(JWT_SECRET)%')] private readonly string $secret) {}

    public function supports(Request $request): ?bool
    {
        return str_starts_with((string) $request->headers->get('Authorization'), 'Bearer ');
    }

    public function authenticate(Request $request): SelfValidatingPassport
    {
        $token = substr((string) $request->headers->get('Authorization'), 7);
        $parts = explode('.', $token);
        if (count($parts) !== 3 || $this->secret === '') {
            throw new AuthenticationException('Jeton Bearer invalide.');
        }
        [$header64, $payload64, $signature64] = $parts;
        $header = json_decode($this->decode($header64), true);
        $payload = json_decode($this->decode($payload64), true);
        $signature = $this->decode($signature64);
        $expected = hash_hmac('sha256', $header64.'.'.$payload64, $this->secret, true);
        if (!is_array($header) || ($header['alg'] ?? null) !== 'HS256'
            || !is_array($payload) || !is_string($payload['sub'] ?? null)
            || !hash_equals($expected, $signature)
            || !is_numeric($payload['exp'] ?? null) || (int) $payload['exp'] <= time()) {
            throw new AuthenticationException('Jeton JWT invalide ou expiré.');
        }
        $roles = is_array($payload['roles'] ?? null) ? array_values(array_filter($payload['roles'], 'is_string')) : ['ROLE_API'];
        return new SelfValidatingPassport(new UserBadge($payload['sub'], fn (string $id) => new ApiUser($id, $roles)));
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

    private function decode(string $part): string
    {
        $decoded = base64_decode(strtr($part, '-_', '+/').str_repeat('=', (4 - strlen($part) % 4) % 4), true);
        if ($decoded === false) throw new AuthenticationException('Encodage JWT invalide.');
        return $decoded;
    }
}
