<?php
declare(strict_types=1);
namespace App\Command;

use App\Service\CustomerStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:verify-names', description: 'Check split names match the legacy full_name (exit 1 on mismatch)')]
final class VerifyNamesCommand extends Command
{
    public function __construct(private CustomerStore $store) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $counts = $this->store->counts();
        $verify = $this->store->verify();
        $output->writeln(sprintf(
            'stage=%s total=%d migrated=%d pending=%d checked=%d mismatches=%d',
            $this->store->stage(), $counts['total'], $counts['migrated'], $counts['pending'],
            $verify['checked'], $verify['mismatches']
        ));
        return 0 === $verify['mismatches'] ? Command::SUCCESS : Command::FAILURE;
    }
}
