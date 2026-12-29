<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * EXPAND step of expand-contract. Only additive and nullable, so old code
 * keeps working and the deploy needs no downtime. The data move happens
 * afterwards, in batches, outside the migration (app:backfill-names).
 */
final class Version20260101000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Expand: add nullable first_name/last_name next to full_name';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('customer');
        $table->addColumn('first_name', 'string', ['length' => 100, 'notnull' => false]);
        $table->addColumn('last_name', 'string', ['length' => 100, 'notnull' => false]);
        $table->addIndex(['last_name'], 'idx_customer_last_name');
    }

    public function down(Schema $schema): void
    {
        // Rollback of expand: full_name was never touched, so nothing is lost.
        $table = $schema->getTable('customer');
        $table->dropIndex('idx_customer_last_name');
        $table->dropColumn('first_name');
        $table->dropColumn('last_name');
    }
}
