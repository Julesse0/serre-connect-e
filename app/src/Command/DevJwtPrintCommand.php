<?php

namespace App\Command;

use App\Security\DevJwks;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Émet un jeton de test, signé par la clé de développement éphémère ({@see DevJwks}).
 *
 * Aucune route HTTP n'émet de jeton (l'API est un resource server) : une telle route survivrait en
 * production. Cette commande console n'est elle-même utilisable qu'en dehors de la production, et sert
 * à curl, aux tests manuels, et au job Schemathesis de la CI (voir .github/workflows/ci.yml).
 */
#[AsCommand(name: 'app:dev-jwt:print', description: "Affiche un jeton Bearer de test (RS256), signé par la clé de développement.")]
final class DevJwtPrintCommand extends Command
{
    public function __construct(
        private readonly DevJwks $jwks,
        #[Autowire('%env(APP_ENV)%')] private readonly string $appEnv,
        #[Autowire('%env(JWT_ISSUER)%')] private readonly string $issuer,
        #[Autowire('%env(JWT_AUDIENCE)%')] private readonly string $audience,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('sub', null, InputOption::VALUE_REQUIRED, 'Identité (revendication sub) du jeton.', 'dev-exploitant-1')
            ->addOption('roles', null, InputOption::VALUE_REQUIRED, 'Rôles séparés par des virgules.', 'ROLE_EXPLOITANT,ROLE_PASSERELLE,ROLE_ACTIONNEUR')
            ->addOption('device-id', null, InputOption::VALUE_REQUIRED, "Identifiant de l'actionneur associé au jeton.", '1')
            ->addOption('ttl', null, InputOption::VALUE_REQUIRED, "Durée de validité en secondes.", '86400')
            ->addOption('raw', null, InputOption::VALUE_NONE, 'N\'affiche que le jeton, sans aucun habillage (pour les scripts).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if ($this->appEnv === 'prod') {
            $io->error("La commande app:dev-jwt:print est désactivée en production : l'API ne doit jamais émettre de jeton.");
            return Command::FAILURE;
        }

        $sub = (string) $input->getOption('sub');
        $roles = array_values(array_filter(array_map('trim', explode(',', (string) $input->getOption('roles')))));
        $deviceId = filter_var($input->getOption('device-id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $ttl = (int) $input->getOption('ttl');
        if ($deviceId === false) {
            $io->error('--device-id doit être un entier positif.');
            return Command::FAILURE;
        }

        $payload = json_encode([
            'sub' => $sub,
            'roles' => $roles,
            'device_id' => $deviceId,
            'iss' => $this->issuer,
            'aud' => $this->audience,
            'iat' => time(),
            'exp' => time() + max(1, $ttl),
        ], JSON_THROW_ON_ERROR);

        $algorithmManager = new AlgorithmManager([new RS256()]);
        $jws = (new JWSBuilder($algorithmManager))
            ->create()
            ->withPayload($payload)
            ->addSignature($this->jwks->privateJwk(), ['alg' => 'RS256'])
            ->build();
        $token = (new CompactSerializer())->serialize($jws, 0);

        if ($input->getOption('raw')) {
            $output->writeln($token);
            return Command::SUCCESS;
        }

        $io->title('Jeton de développement (RS256)');
        $io->text(["sub        : $sub", 'roles      : ' . implode(', ', $roles), "device_id : $deviceId", "exp        : dans {$ttl}s"]);
        $io->writeln($token);
        $io->newLine();
        $io->text('Exemple :');
        $io->writeln(sprintf('curl -H "Authorization: Bearer %s" http://localhost:3000/v1/greenhouses', $token));

        return Command::SUCCESS;
    }
}
