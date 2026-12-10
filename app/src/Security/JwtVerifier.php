<?php

namespace App\Security;

use Jose\Component\Checker\AlgorithmChecker;
use Jose\Component\Checker\AudienceChecker;
use Jose\Component\Checker\ClaimCheckerManager;
use Jose\Component\Checker\ExpirationTimeChecker;
use Jose\Component\Checker\HeaderCheckerManager;
use Jose\Component\Checker\IssuerChecker;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSTokenSupport;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Symfony\Component\Clock\Clock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Vérifie un jeton d'accès JWT avec `web-token/jwt-library` (on ne code pas la vérification à la main) :
 * signature RS256 contre la JWKS de confiance, puis les revendications `exp`, `iss` et `aud`.
 *
 * L'algorithme est imposé côté serveur : seul RS256 est instancié dans l'AlgorithmManager, il n'est
 * jamais lu depuis l'en-tête `alg` du jeton, et `none` n'est jamais accepté.
 */
final class JwtVerifier
{
    private readonly AlgorithmManager $algorithms;
    private readonly JWSVerifier $verifier;
    private readonly CompactSerializer $serializer;
    private readonly HeaderCheckerManager $headerChecker;
    private readonly ClaimCheckerManager $claimChecker;

    public function __construct(
        private readonly DevJwks $jwks,
        #[Autowire('%env(JWT_ISSUER)%')] private readonly string $issuer,
        #[Autowire('%env(JWT_AUDIENCE)%')] private readonly string $audience,
    ) {
        $this->algorithms = new AlgorithmManager([new RS256()]);
        $this->verifier = new JWSVerifier($this->algorithms);
        $this->serializer = new CompactSerializer();
        $this->headerChecker = new HeaderCheckerManager([new AlgorithmChecker(['RS256'])], [new JWSTokenSupport()]);
        $this->claimChecker = new ClaimCheckerManager([
            new ExpirationTimeChecker(new Clock()),
            new IssuerChecker([$this->issuer]),
            new AudienceChecker($this->audience),
        ]);
    }

    /**
     * @return array<string, mixed> les revendications du jeton, une fois entièrement vérifié.
     *
     * @throws \Throwable si la structure, la signature, l'algorithme ou une revendication est invalide.
     *                     L'appelant (JwtAuthenticator) traduit systématiquement cette exception en 401 ;
     *                     elle ne doit jamais atteindre le client sous forme de 500.
     */
    public function verify(string $token): array
    {
        $jws = $this->serializer->unserialize($token);
        $this->headerChecker->check($jws, 0);

        // verify() (web-token >= 4.3) remplace verifyWithKeySet(), dépréciée et retirée en 5.0.
        if (!$this->verifier->verify($jws, $this->jwks->publicJwks(), 0)->isVerified()) {
            throw new \RuntimeException('Signature JWT invalide.');
        }

        $claims = json_decode($jws->getPayload() ?? '', true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($claims) || !is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new \RuntimeException('Revendication "sub" absente ou invalide.');
        }

        $this->claimChecker->check($claims, ['exp', 'iss', 'aud']);

        return $claims;
    }
}
