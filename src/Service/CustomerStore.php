<?php
declare(strict_types=1);
namespace App\Service;

use Doctrine\DBAL\Connection;

/**
 * DBAL access that adapts to the current schema stage, which is the whole
 * point of expand-contract: the same deployed code must work before, during
 * and after the column split.
 *
 * Stages: legacy (full_name only) -> expand (full_name + first/last,
 * dual-write) -> contracted (first/last only).
 */
final class CustomerStore
{
    public const DEMO_CUSTOMERS = [
        ['Ana Beatriz Souza', 'ana.souza@example.com'],
        ['Bruno Carvalho', 'bruno.carvalho@example.com'],
        ['Carla Mendes Rocha', 'carla.rocha@example.com'],
        ['Diego Ferreira', 'diego.ferreira@example.com'],
        ['Elisa Prado', 'elisa.prado@example.com'],
        ['Fabio Teixeira Lima', 'fabio.lima@example.com'],
        ['Gabriela Nunes', 'gabriela.nunes@example.com'],
        ['Henrique Alves', 'henrique.alves@example.com'],
        ['Isabela Costa', 'isabela.costa@example.com'],
        ['Joao Pedro Martins', 'joao.martins@example.com'],
        ['Karina Duarte', 'karina.duarte@example.com'],
        ['Lucas Oliveira Santos', 'lucas.santos@example.com'],
    ];

    public function __construct(private Connection $connection) {}

    /** @return list<string> */
    public function columns(): array
    {
        $schemaManager = $this->connection->createSchemaManager();
        if (!$schemaManager->tablesExist(['customer'])) {
            return [];
        }
        // DBAL 4 returns a list of Column objects, not a name-keyed map.
        return array_map(
            static fn ($column): string => mb_strtolower($column->getName()),
            $schemaManager->introspectTable('customer')->getColumns()
        );
    }

    public function stage(): string
    {
        $columns = $this->columns();
        if ([] === $columns) {
            return 'not-installed';
        }
        $hasFull = \in_array('full_name', $columns, true);
        $hasSplit = \in_array('first_name', $columns, true) && \in_array('last_name', $columns, true);
        return match (true) {
            $hasFull && $hasSplit => 'expand',
            $hasFull => 'legacy',
            $hasSplit => 'contracted',
            default => 'unknown',
        };
    }

    /** @return array<string,mixed> */
    public function status(): array
    {
        $stage = $this->stage();
        $counts = ['total' => 0, 'migrated' => 0, 'pending' => 0, 'mismatches' => 0];
        if ('not-installed' !== $stage) {
            $counts = $this->counts();
        }
        return [
            'stage' => $stage,
            'columns' => $this->columns(),
            'counts' => $counts,
            'readyToContract' => 'expand' === $stage && 0 === $counts['pending'] && 0 === $counts['mismatches'] && $counts['total'] > 0,
            'customers' => 'not-installed' === $stage ? [] : $this->listCustomers(),
        ];
    }

    /** @return array{total:int,migrated:int,pending:int,mismatches:int} */
    public function counts(): array
    {
        $stage = $this->stage();
        $total = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM customer');
        if ('legacy' === $stage) {
            return ['total' => $total, 'migrated' => 0, 'pending' => $total, 'mismatches' => 0];
        }
        if ('contracted' === $stage) {
            return ['total' => $total, 'migrated' => $total, 'pending' => 0, 'mismatches' => 0];
        }
        $pending = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM customer WHERE first_name IS NULL');
        return [
            'total' => $total,
            'migrated' => $total - $pending,
            'pending' => $pending,
            'mismatches' => $this->verify()['mismatches'],
        ];
    }

    /**
     * Consistency check for the expand phase: every migrated row must split
     * exactly the way NameSplitter splits its legacy full_name.
     * @return array{checked:int,mismatches:int,mismatchIds:list<int>}
     */
    public function verify(): array
    {
        if ('expand' !== $this->stage()) {
            return ['checked' => 0, 'mismatches' => 0, 'mismatchIds' => []];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, full_name, first_name, last_name FROM customer WHERE first_name IS NOT NULL ORDER BY id'
        );
        $mismatchIds = [];
        foreach ($rows as $row) {
            $expected = NameSplitter::split((string) $row['full_name']);
            if ($expected['first'] !== (string) $row['first_name'] || $expected['last'] !== (string) ($row['last_name'] ?? '')) {
                $mismatchIds[] = (int) $row['id'];
            }
        }
        return ['checked' => \count($rows), 'mismatches' => \count($mismatchIds), 'mismatchIds' => $mismatchIds];
    }

    /**
     * Batched, idempotent backfill: only rows still pending are touched, so
     * re-running (or resuming after a crash) never rewrites migrated rows.
     * @return array{processed:int,remaining:int,batchSize:int}
     */
    public function backfillBatch(int $batchSize): array
    {
        if ('expand' !== $this->stage()) {
            throw new \DomainException('Backfill only runs in the expand stage (full_name + first/last present).');
        }
        $batchSize = max(1, min(500, $batchSize));
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, full_name FROM customer WHERE first_name IS NULL ORDER BY id LIMIT '.$batchSize
        );
        $this->connection->transactional(function () use ($rows): void {
            foreach ($rows as $row) {
                $parts = NameSplitter::split((string) $row['full_name']);
                $this->connection->update('customer', [
                    'first_name' => $parts['first'],
                    'last_name' => $parts['last'],
                ], ['id' => (int) $row['id']]);
            }
        });
        return [
            'processed' => \count($rows),
            'remaining' => $this->counts()['pending'],
            'batchSize' => $batchSize,
        ];
    }

    /**
     * Dual-write create: during expand both representations are written, so
     * old and new readers stay correct. Before/after, only what exists.
     * @return array<string,mixed>
     */
    public function createCustomer(string $fullName, string $email): array
    {
        $fullName = trim((string) preg_replace('/\s+/u', ' ', $fullName));
        $email = mb_strtolower(trim($email));
        if (mb_strlen($fullName) < 2) {
            throw new \InvalidArgumentException('fullName must have at least 2 characters.');
        }
        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('email is not valid.');
        }
        $stage = $this->stage();
        if ('not-installed' === $stage) {
            throw new \DomainException('Run the migrations first.');
        }
        $exists = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM customer WHERE email = ?', [$email]);
        if ($exists > 0) {
            throw new \DomainException('email already registered.');
        }
        $parts = NameSplitter::split($fullName);
        $data = ['email' => $email];
        if ('contracted' !== $stage) {
            $data['full_name'] = $fullName;
        }
        if ('legacy' !== $stage) {
            $data['first_name'] = $parts['first'];
            $data['last_name'] = $parts['last'];
        }
        $this->connection->insert('customer', $data);
        $id = (int) $this->connection->lastInsertId();
        return ['id' => $id, 'stage' => $stage, 'written' => array_keys($data)] + $data;
    }

    /** Seeds legacy-shaped rows: split columns stay NULL, i.e. pending. */
    public function seedDemo(): int
    {
        $stage = $this->stage();
        if ('not-installed' === $stage) {
            throw new \DomainException('Run the migrations first.');
        }
        $this->connection->executeStatement('DELETE FROM customer');
        foreach (self::DEMO_CUSTOMERS as [$name, $email]) {
            $data = ['email' => $email];
            if ('contracted' === $stage) {
                $parts = NameSplitter::split($name);
                $data['first_name'] = $parts['first'];
                $data['last_name'] = $parts['last'];
            } else {
                // Legacy rows on purpose: the backfill has real work to do.
                $data['full_name'] = $name;
            }
            $this->connection->insert('customer', $data);
        }
        return \count(self::DEMO_CUSTOMERS);
    }

    /** @return list<array<string,mixed>> */
    public function listCustomers(int $limit = 20): array
    {
        $columns = $this->columns();
        $select = ['id', 'email'];
        foreach (['full_name', 'first_name', 'last_name'] as $column) {
            if (\in_array($column, $columns, true)) {
                $select[] = $column;
            }
        }
        return $this->connection->fetchAllAssociative(
            'SELECT '.implode(', ', $select).' FROM customer ORDER BY id LIMIT '.max(1, $limit)
        );
    }
}
