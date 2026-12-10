<?php

namespace App\Webhook;

/**
 * Signature des webhooks : HMAC-SHA256 de `<horodatage>.<corps brut>`, envoyée dans
 * `Webhook-Signature: t=<horodatage>,v1=<hex>`. L'horodatage fait partie du message signé : un récepteur
 * qui refuse les horodatages de plus de 5 minutes rend un message capturé inutilisable pour un rejeu.
 */
final class WebhookSigner
{
    public const TOLERANCE_SECONDS = 300;

    public static function signature(string $secret, int $timestamp, string $body): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $secret);
    }

    public static function header(string $secret, int $timestamp, string $body): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, self::signature($secret, $timestamp, $body));
    }

    /** Génère un secret d'abonnement (affiché une seule fois à la création). */
    public static function generateSecret(): string
    {
        return 'whsec_'.bin2hex(random_bytes(24));
    }
}
