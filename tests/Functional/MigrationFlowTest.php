<?php
declare(strict_types=1);
namespace App\Tests\Functional;

use App\Service\CustomerStore;
use App\Service\MigrationRunner;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The full expand-contract story against a real SQLite file, running the
 * real Doctrine Migrations console commands up and down.
 */
final class MigrationFlowTest extends WebTestCase
{
    private CustomerStore $store;
    private MigrationRunner $migrations;

    protected function setUp(): void
    {
        self::createClient();
        $container = self::getContainer();
        $this->store = $container->get(CustomerStore::class);
        $this->migrations = $container->get(MigrationRunner::class);
        // Fresh database file per test.
        $container->get(Connection::class)->close();
        $dbFile = \dirname(__DIR__, 2).'/var/test.db';
        if (file_exists($dbFile)) {
            unlink($dbFile);
        }
    }

    public function testExpandBackfillContractAndRollback(): void
    {
        // 1) Expand: baseline + nullable split columns.
        $run = $this->migrations->migrateTo(MigrationRunner::EXPAND);
        self::assertSame(0, $run['exitCode'], $run['output']);
        self::assertSame('expand', $this->store->stage());
        self::assertSame(['id', 'full_name', 'email', 'first_name', 'last_name'], $this->store->columns());

        // 2) Legacy-shaped data: everything pending.
        self::assertSame(12, $this->store->seedDemo());
        self::assertSame(['total' => 12, 'migrated' => 0, 'pending' => 12, 'mismatches' => 0], $this->store->counts());

        // Contract must refuse while rows are pending (guard in preUp).
        $refused = $this->migrations->migrateTo(MigrationRunner::CONTRACT);
        self::assertNotSame(0, $refused['exitCode']);
        self::assertStringContainsString('Refusing to contract', $refused['output']);
        self::assertSame('expand', $this->store->stage());

        // 3) Batched backfill: 5 + 5 + 2, then idempotent no-op.
        self::assertSame(['processed' => 5, 'remaining' => 7, 'batchSize' => 5], $this->store->backfillBatch(5));
        self::assertSame(['processed' => 5, 'remaining' => 2, 'batchSize' => 5], $this->store->backfillBatch(5));
        self::assertSame(['processed' => 2, 'remaining' => 0, 'batchSize' => 5], $this->store->backfillBatch(5));
        self::assertSame(0, $this->store->backfillBatch(5)['processed'], 're-running the backfill must be a no-op');

        // 4) Consistency: every split matches its legacy full_name.
        self::assertSame(['checked' => 12, 'mismatches' => 0, 'mismatchIds' => []], $this->store->verify());

        // 5) Dual-write: a new customer fills both shapes at once.
        $created = $this->store->createCustomer('Marina Lopes Prado', 'marina.prado@example.com');
        self::assertSame('Marina Lopes Prado', $created['full_name']);
        self::assertSame('Marina', $created['first_name']);
        self::assertSame('Lopes Prado', $created['last_name']);
        self::assertSame(13, $this->store->counts()['total']);
        self::assertSame(0, $this->store->counts()['pending']);

        // 6) Contract: full_name is dropped, data survives in split columns.
        $run = $this->migrations->migrateTo(MigrationRunner::CONTRACT);
        self::assertSame(0, $run['exitCode'], $run['output']);
        self::assertSame('contracted', $this->store->stage());
        self::assertSame(['id', 'email', 'first_name', 'last_name'], $this->store->columns());
        $rows = $this->store->listCustomers(20);
        self::assertCount(13, $rows);
        self::assertSame('Ana', $rows[0]['first_name']);
        self::assertSame('Beatriz Souza', $rows[0]['last_name']);

        // Writes still work after contract (split columns only).
        $after = $this->store->createCustomer('Rafael Dias', 'rafael.dias@example.com');
        self::assertArrayNotHasKey('full_name', $after);
        self::assertSame(14, $this->store->counts()['total']);

        // 7) Rollback of contract: full_name rebuilt from the split columns.
        $run = $this->migrations->migrateTo(MigrationRunner::EXPAND);
        self::assertSame(0, $run['exitCode'], $run['output']);
        self::assertSame('expand', $this->store->stage());
        $rows = $this->store->listCustomers(20);
        self::assertSame('Ana Beatriz Souza', $rows[0]['full_name']);
        self::assertSame('Rafael Dias', $rows[13]['full_name']);
        self::assertSame(0, $this->store->verify()['mismatches']);

        // 8) Rollback of expand: split columns dropped, legacy intact.
        $run = $this->migrations->migrateTo(MigrationRunner::BASELINE);
        self::assertSame(0, $run['exitCode'], $run['output']);
        self::assertSame('legacy', $this->store->stage());
        // Column order differs after the contract rollback re-added full_name last.
        self::assertEqualsCanonicalizing(['id', 'full_name', 'email'], $this->store->columns());
        self::assertSame(14, $this->store->counts()['total']);
    }

    public function testVerifyDetectsMismatch(): void
    {
        $this->migrations->migrateTo(MigrationRunner::EXPAND);
        $this->store->seedDemo();
        $this->store->backfillBatch(500);
        self::assertSame(0, $this->store->verify()['mismatches']);

        $connection = self::getContainer()->get(Connection::class);
        $connection->update('customer', ['last_name' => 'Wrong'], ['id' => 1]);
        $verify = $this->store->verify();
        self::assertSame(1, $verify['mismatches']);
        self::assertSame([1], $verify['mismatchIds']);
        self::assertFalse($this->store->status()['readyToContract']);
    }
}
