<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216000400 extends AbstractMigration
{
    public function getDescription(): string { return 'Add document folders and item association'; }
    public function up(Schema $schema): void { $this->addSql('ALTER TABLE stored_file ADD folder_name VARCHAR(120) DEFAULT NULL'); }
    public function down(Schema $schema): void { $this->addSql('ALTER TABLE stored_file DROP folder_name'); }
}
