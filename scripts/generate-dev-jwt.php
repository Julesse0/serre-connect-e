<?php

// Usage : php scripts/generate-dev-jwt.php [--sub=...] [--roles=ROLE_A,ROLE_B] [--ttl=3600]
//
// Émet un jeton de test signé par la clé de développement éphémère de CETTE instance de l'API
// (voir App\Security\DevJwks) : exécuter ce script dans le même conteneur que celui qui sert
// les requêtes (ex. `docker compose exec web php scripts/generate-dev-jwt.php`), afin que la
// clé privée utilisée pour signer corresponde à la JWKS que l'API utilise pour vérifier.
// Ce script ne fait qu'appeler `bin/console app:dev-jwt:print --raw`, qui seul sait construire
// un jeton conforme (RS256, iss, aud) : on ne code pas la signature à la main ici.

$args = array_slice($argv, 1);
$binConsole = __DIR__ . '/../app/bin/console';
if (!is_file($binConsole)) {
    $binConsole = __DIR__ . '/../bin/console';
}

$command = array_merge(['php', $binConsole, 'app:dev-jwt:print', '--raw'], $args);
$process = proc_open($command, [1 => STDOUT, 2 => STDERR], $pipes);
if ($process === false) {
    fwrite(STDERR, "Erreur : impossible de lancer bin/console.\n");
    exit(1);
}
exit(proc_close($process));
