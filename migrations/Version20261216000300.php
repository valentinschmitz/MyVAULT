<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216000300 extends AbstractMigration
{
    public function getDescription(): string { return 'Add account session version for immediate session revocation'; }
    public function up(Schema $schema): void { $this->addSql('ALTER TABLE app_user ADD session_version INT NOT NULL DEFAULT 0'); }
    public function down(Schema $schema): void { $this->addSql('ALTER TABLE app_user DROP session_version'); }
}
