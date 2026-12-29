<?php
declare(strict_types=1);
namespace App\Command;

use App\Service\CustomerStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:backfill-names', description: 'Backfill first/last name from full_name in idempotent batches')]
final class BackfillNamesCommand extends Command
{
    public function __construct(private CustomerStore $store) { parent::__construct(); }

    protected function configure(): void
    {
        $this->addOption('batch', null, InputOption::VALUE_REQUIRED, 'Rows per batch', '100');
        $this->addOption('max-batches', null, InputOption::VALUE_REQUIRED, 'Stop after N batches (0 = until done)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $batch = max(1, (int) $input->getOption('batch'));
        $maxBatches = max(0, (int) $input->getOption('max-batches'));
        $total = 0;
        $batches = 0;
        do {
            $result = $this->store->backfillBatch($batch);
            $total += $result['processed'];
            ++$batches;
            $output->writeln(sprintf('batch %d: processed %d, remaining %d', $batches, $result['processed'], $result['remaining']));
        } while ($result['remaining'] > 0 && $result['processed'] > 0 && (0 === $maxBatches || $batches < $maxBatches));
        $output->writeln(sprintf('Done. %d row(s) migrated in %d batch(es); %d pending.', $total, $batches, $result['remaining']));
        return Command::SUCCESS;
    }
}
