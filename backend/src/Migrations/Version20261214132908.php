<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261214132908 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE tournament_co_organizer (tournament_id INT NOT NULL, user_id INT NOT NULL, PRIMARY KEY (tournament_id, user_id))');
        $this->addSql('CREATE INDEX IDX_4675DE2733D1A3E7 ON tournament_co_organizer (tournament_id)');
        $this->addSql('CREATE INDEX IDX_4675DE27A76ED395 ON tournament_co_organizer (user_id)');
        $this->addSql('ALTER TABLE tournament_co_organizer ADD CONSTRAINT FK_4675DE2733D1A3E7 FOREIGN KEY (tournament_id) REFERENCES tournament (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tournament_co_organizer ADD CONSTRAINT FK_4675DE27A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tournament ADD created_by_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE tournament ADD CONSTRAINT FK_BD5FB8D9B03A8386 FOREIGN KEY (created_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_BD5FB8D9B03A8386 ON tournament (created_by_id)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE tournament_co_organizer DROP CONSTRAINT FK_4675DE2733D1A3E7');
        $this->addSql('ALTER TABLE tournament_co_organizer DROP CONSTRAINT FK_4675DE27A76ED395');
        $this->addSql('DROP TABLE tournament_co_organizer');
        $this->addSql('ALTER TABLE tournament DROP CONSTRAINT FK_BD5FB8D9B03A8386');
        $this->addSql('DROP INDEX IDX_BD5FB8D9B03A8386');
        $this->addSql('ALTER TABLE tournament DROP created_by_id');
    }
}
