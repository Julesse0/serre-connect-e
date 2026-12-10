<?php

namespace App\Tests\Webhook;

use App\Webhook\WebhookSigner;
use PHPUnit\Framework\TestCase;

final class WebhookSignerTest extends TestCase
{
    /**
     * Vecteur d'interopérabilité partagé avec le récepteur Node (recepteur-webhook/test/verifier.test.js) :
     * ce que l'API signe en PHP, le récepteur doit pouvoir le vérifier en JavaScript, et inversement.
     */
    public function testSignatureMatchesTheVectorVerifiedByTheNodeReceiver(): void
    {
        self::assertSame(
            '504c781a9036724988b09df90c9e4ace1a3617221752d44c68020372afefeeef',
            WebhookSigner::signature('whsec_test_vector', 1765200000, '{"hello":"world"}'),
        );
        self::assertSame(
            't=1765200000,v1=504c781a9036724988b09df90c9e4ace1a3617221752d44c68020372afefeeef',
            WebhookSigner::header('whsec_test_vector', 1765200000, '{"hello":"world"}'),
        );
    }

    public function testSignatureCoversTimestampBodyAndSecret(): void
    {
        $reference = WebhookSigner::signature('secret', 1000, 'corps');

        self::assertNotSame($reference, WebhookSigner::signature('secret', 1001, 'corps'), 'L\'horodatage est signé.');
        self::assertNotSame($reference, WebhookSigner::signature('secret', 1000, 'corps '), 'Le corps est signé.');
        self::assertNotSame($reference, WebhookSigner::signature('autre', 1000, 'corps'), 'Le secret est utilisé.');
    }

    public function testGeneratedSecretsAreRandomAndPrefixed(): void
    {
        $a = WebhookSigner::generateSecret();
        $b = WebhookSigner::generateSecret();

        self::assertMatchesRegularExpression('/^whsec_[0-9a-f]{48}$/', $a);
        self::assertNotSame($a, $b);
    }
}
