<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Console\Command;

use MageCopilot\EdgeSync\Service\MviewSubscriptionManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command to verify and repair Mview SQL triggers for typesense_products.
 */
class MviewEnsureCommand extends Command
{
    public function __construct(
        private readonly MviewSubscriptionManager $mviewSubscriptionManager,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('magecopilot:typesense:mview-ensure')
            ->setDescription('Ensure typesense_products Mview changelog table and SQL triggers are active');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->mviewSubscriptionManager->ensureSubscribed()) {
            $output->writeln('<info>[OK] Mview subscription and typesense_products_cl triggers are active.</info>');
            return Command::SUCCESS;
        }

        $output->writeln('<error>[ERROR] Failed to activate typesense_products Mview subscription.</error>');
        return Command::FAILURE;
    }
}
