<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Baseline: the legacy shape. One full_name column, nothing split yet. */
final class Version20260101000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Baseline: customer table with legacy full_name column';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('customer');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('full_name', 'string', ['length' => 190]);
        $table->addColumn('email', 'string', ['length' => 190]);
        $table->setPrimaryKey(['id']);
        $table->addUniqueIndex(['email'], 'uniq_customer_email');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('customer');
    }
}
