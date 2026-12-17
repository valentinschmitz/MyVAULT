<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216000200 extends AbstractMigration
{
    public function getDescription(): string { return 'Track inventory quantity and status movements'; }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE stock_movement (id BIGINT AUTO_INCREMENT NOT NULL, item_id INT NOT NULL, user_id INT DEFAULT NULL, movement_type VARCHAR(24) NOT NULL, quantity_delta INT NOT NULL DEFAULT 0, quantity_after INT NOT NULL, status_before VARCHAR(32) DEFAULT NULL, status_after VARCHAR(32) DEFAULT NULL, occurred_at DATE NOT NULL, created_at DATETIME NOT NULL, INDEX IDX_STOCK_ITEM_DATE (item_id, occurred_at), INDEX IDX_STOCK_DATE (occurred_at), PRIMARY KEY(id), CONSTRAINT FK_STOCK_ITEM FOREIGN KEY (item_id) REFERENCES vault_item (id) ON DELETE CASCADE, CONSTRAINT FK_STOCK_USER FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE SET NULL) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("INSERT INTO stock_movement (item_id, user_id, movement_type, quantity_delta, quantity_after, status_after, occurred_at, created_at) SELECT i.id, i.created_by, 'opening', i.quantity, i.quantity, i.status, COALESCE(i.operation_date, DATE(i.created_at)), i.created_at FROM vault_item i");
    }

    public function down(Schema $schema): void { $this->addSql('DROP TABLE stock_movement'); }
}
