<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;

/**
 * CONTRACT step: drop the legacy column, but only when the backfill is
 * provably complete. preUp aborts the migration if any row is still
 * pending, so this can never silently destroy unmigrated names.
 * Ship it together with code that no longer reads full_name.
 */
final class Version20260101000003 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Contract: drop full_name after the backfill is complete';
    }

    public function preUp(Schema $schema): void
    {
        $pending = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM customer WHERE first_name IS NULL'
        );
        if ($pending > 0) {
            throw new AbortMigration(sprintf(
                'Refusing to contract: %d customer(s) still have no first_name. Run the backfill first.',
                $pending
            ));
        }
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('customer')->dropColumn('full_name');
    }

    public function down(Schema $schema): void
    {
        // Rollback of contract: re-add full_name and rebuild it from the
        // split columns. String concatenation differs per platform, which
        // is exactly the kind of detail to keep explicit in a migration.
        // addSql keeps statement order explicit: column first, then backfill.
        $this->addSql('ALTER TABLE customer ADD full_name VARCHAR(190) DEFAULT NULL');
        $platform = $this->connection->getDatabasePlatform();
        $expression = $platform instanceof AbstractMySQLPlatform
            ? "TRIM(CONCAT(first_name, ' ', COALESCE(last_name, '')))"
            : "TRIM(first_name || ' ' || COALESCE(last_name, ''))";
        $this->addSql('UPDATE customer SET full_name = '.$expression);
    }
}
