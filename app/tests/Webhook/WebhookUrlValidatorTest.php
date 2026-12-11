<?php

namespace App\Tests\Webhook;

use App\Webhook\WebhookUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Refus des cibles privées, locales ou ambiguës (anti-SSRF, correctif S9 repris en S12). */
final class WebhookUrlValidatorTest extends TestCase
{
    #[DataProvider('refusedUrls')]
    public function testRefusesUnsafeUrls(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new WebhookUrlValidator())->validate($url);
    }

    public static function refusedUrls(): iterable
    {
        yield 'http en clair' => ['http://93.184.216.34/hook'];
        yield 'schéma exotique' => ['ftp://93.184.216.34/hook'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'sans schéma' => ['93.184.216.34/hook'];
        yield 'vide' => [''];
        yield 'identifiants dans l\'URL' => ['https://admin:secret@93.184.216.34/hook'];
        yield 'espace dans l\'URL' => ["https://93.184.216.34/ho ok"];
        yield 'loopback' => ['https://127.0.0.1/hook'];
        yield 'loopback IPv6' => ['https://[::1]/hook'];
        yield '10/8' => ['https://10.0.0.5/hook'];
        yield '172.16/12' => ['https://172.20.1.1/hook'];
        yield '192.168/16' => ['https://192.168.1.10/hook'];
        yield 'métadonnées cloud' => ['https://169.254.169.254/latest/meta-data/'];
        yield 'CGNAT' => ['https://100.64.0.1/hook'];
        yield 'adresse non spécifiée' => ['https://0.0.0.0/hook'];
        yield 'IPv4 mappée en IPv6' => ['https://[::ffff:127.0.0.1]/hook'];
        yield 'IPv6 unique locale' => ['https://[fd00::1]/hook'];
        yield 'IPv6 lien local' => ['https://[fe80::1]/hook'];
        yield 'multicast' => ['https://224.0.0.1/hook'];
        yield 'localhost' => ['https://localhost/hook'];
        yield 'sous-domaine localhost' => ['https://api.localhost/hook'];
        yield 'suffixe .internal' => ['https://db.internal/hook'];
        yield 'IPv4 en décimal' => ['https://2130706433/hook'];
        yield 'IPv4 en hexadécimal' => ['https://0x7f000001/hook'];
        yield 'IPv4 en octal' => ['https://0177.0.0.1/hook'];
    }

    public function testAcceptsHttpsUrlOnPublicAddress(): void
    {
        (new WebhookUrlValidator())->validate('https://93.184.216.34/hook?source=serre');
        (new WebhookUrlValidator())->validate('https://[2606:2800:220:1:248:1893:25c8:1946]:8443/hook');
        $this->addToAssertionCount(2);
    }

    public function testLocalDemoModeAllowsHttpAndPrivateTargets(): void
    {
        $validator = new WebhookUrlValidator(allowPrivateTargets: true);
        $validator->validate('http://127.0.0.1:4000/webhook');
        $validator->validate('http://localhost:4000/webhook');
        $this->addToAssertionCount(2);

        // Même en démonstration, un schéma exotique et des identifiants dans l'URL restent refusés.
        $this->expectException(\InvalidArgumentException::class);
        $validator->validate('ftp://127.0.0.1/hook');
    }
}
