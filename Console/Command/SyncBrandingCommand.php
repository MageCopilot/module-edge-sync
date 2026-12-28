<?php
declare(strict_types=1);

namespace MageCopilot\EdgeSync\Console\Command;

use MageCopilot\EdgeSync\Service\StorefrontBrandingPublisher;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * CLI command to push Admin Storefront Branding settings into Typesense RAM.
 */
class SyncBrandingCommand extends Command
{
    /**
     * @param StorefrontBrandingPublisher $publisher
     * @param string|null $name
     */
    public function __construct(
        private readonly StorefrontBrandingPublisher $publisher,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('magecopilot:typesense:sync-branding')
            ->setDescription('Publish storefront branding configuration for active stores into Typesense');
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $result = $this->publisher->publishAllStores();
            $published = (int) ($result['published_count'] ?? 0);
            $skipped = (int) ($result['skipped_count'] ?? 0);
            $output->writeln(sprintf(
                '<info>[OK] Storefront branding synced (published: %d, skipped: %d).</info>',
                $published,
                $skipped
            ));
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln('<error>[ERROR] Storefront branding sync failed: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }
    }
}
