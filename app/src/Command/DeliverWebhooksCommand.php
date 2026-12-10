<?php

namespace App\Command;

use App\Webhook\WebhookDispatcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:webhooks:deliver', description: 'Livre les webhooks en attente (une passe, ou en boucle avec --loop).')]
final class DeliverWebhooksCommand extends Command
{
    public function __construct(private readonly WebhookDispatcher $dispatcher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('loop', null, InputOption::VALUE_NONE, 'Tourne sans fin (worker).')
            ->addOption('sleep', null, InputOption::VALUE_REQUIRED, 'Pause entre deux passes, en secondes.', '2')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Livraisons traitées par passe.', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $limit = max(1, (int) $input->getOption('limit'));
        $sleep = max(1, (int) $input->getOption('sleep'));
        do {
            $count = $this->dispatcher->deliverDue($limit);
            if ($count > 0 || !$input->getOption('loop')) {
                $output->writeln(sprintf('%d livraison(s) traitée(s).', $count));
            }
            if ($input->getOption('loop')) {
                sleep($sleep);
            }
        } while ($input->getOption('loop'));

        return Command::SUCCESS;
    }
}
