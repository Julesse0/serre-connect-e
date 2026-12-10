<?php

namespace App\Webhook;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Valide l'URL d'un abonné avant de l'enregistrer (anti-SSRF, S9/S12) : https obligatoire, pas
 * d'identifiants dans l'URL, et aucune adresse privée, locale ou réservée — qu'elle soit écrite en
 * clair ou obtenue en résolvant le nom d'hôte. Au moment de la livraison, le client HTTP refuse
 * encore les adresses privées (voir {@see WebhookDispatcher}) : la résolution DNS peut avoir changé.
 */
final class WebhookUrlValidator
{
    public const MAX_LENGTH = 500;

    public function __construct(
        /** Réservé aux démonstrations locales : autorise http et les adresses privées (récepteur de test sur localhost). */
        #[Autowire('%env(bool:WEBHOOK_ALLOW_PRIVATE_TARGETS)%')]
        private readonly bool $allowPrivateTargets = false,
    ) {}

    /** @throws \InvalidArgumentException avec un message destiné à l'appelant de l'API */
    public function validate(string $url): void
    {
        if ($url === '' || strlen($url) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new \InvalidArgumentException('L\'URL est vide, trop longue ou contient des caractères interdits.');
        }
        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('L\'URL est invalide.');
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($this->allowPrivateTargets && $scheme === 'http')) {
            throw new \InvalidArgumentException('L\'URL doit utiliser https.');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('L\'URL ne doit pas contenir d\'identifiants.');
        }
        if ($this->allowPrivateTargets) {
            return;
        }

        $host = strtolower(trim($parts['host'], '[]'));
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$literal) {
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
                throw new \InvalidArgumentException('L\'URL ne doit pas viser une adresse locale ou privée.');
            }
            // 2130706433, 0x7f.1, 017700000001... : des formes numériques que certaines piles réseau lisent comme une IPv4.
            if (preg_match('/^[0-9a-fx.]+$/', $host) === 1 && preg_match('/[a-wyz]/', $host) !== 1) {
                throw new \InvalidArgumentException('L\'hôte de l\'URL est invalide.');
            }
        }

        $addresses = $literal ? [$host] : $this->resolve($host);
        if ($addresses === []) {
            throw new \InvalidArgumentException('Le nom d\'hôte de l\'URL ne se résout pas.');
        }
        foreach ($addresses as $address) {
            if (!self::isPublicAddress($address)) {
                throw new \InvalidArgumentException('L\'URL ne doit pas viser une adresse locale ou privée.');
            }
        }
    }

    public static function isPublicAddress(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false
            && !IpUtils::checkIp($ip, IpUtils::PRIVATE_SUBNETS)
            && !IpUtils::checkIp($ip, ['224.0.0.0/4', 'ff00::/8']); // multicast
    }

    /** @return list<string> toutes les adresses A et AAAA du nom */
    private function resolve(string $host): array
    {
        $records = @dns_get_record($host.'.', DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(
            static fn (array $record): ?string => $record['ip'] ?? $record['ipv6'] ?? null,
            $records,
        )));
    }
}
