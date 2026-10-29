<?php

// Usage: JWT_SECRET='secret-configure-dans-app/.env.local' php scripts/generate-dev-jwt.php
$secret = getenv('JWT_SECRET');
if (!is_string($secret) || $secret === '') {
    fwrite(STDERR, "Erreur : définis la variable d'environnement JWT_SECRET.\n");
    exit(1);
}
$base64url = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
$header = $base64url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
$payload = $base64url(json_encode([
    'sub' => 'tp4-local-test',
    'roles' => ['ROLE_API'],
    'iat' => time(),
    'exp' => time() + 3600,
], JSON_THROW_ON_ERROR));
$signature = $base64url(hash_hmac('sha256', $header . '.' . $payload, $secret, true));
echo $header . '.' . $payload . '.' . $signature . PHP_EOL;
