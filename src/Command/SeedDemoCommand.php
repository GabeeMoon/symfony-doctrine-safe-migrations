<?php
declare(strict_types=1);
namespace App\Command;

use App\Service\CustomerStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:seed-demo', description: 'Seed 12 legacy-shaped customers (split columns pending)')]
final class SeedDemoCommand extends Command
{
    public function __construct(private CustomerStore $store) { parent::__construct(); }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln(sprintf('Seeded %d customers in stage "%s".', $this->store->seedDemo(), $this->store->stage()));
        return Command::SUCCESS;
    }
}
