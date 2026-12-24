<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261215044208 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE draft_team ADD tie_group VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE draft_team ADD is_ready BOOLEAN DEFAULT false NOT NULL');
        $this->addSql('ALTER TABLE tournament ADD checkin_opens_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE tournament ADD checkin_deadline TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE tournament ADD draft_lobby_phase VARCHAR(30) DEFAULT \'assigning_captains\' NOT NULL');
        $this->addSql('ALTER TABLE tournament ADD roll_deadline TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE tournament_registration ADD checkin_status VARCHAR(20) DEFAULT \'pending\' NOT NULL');
        $this->addSql('ALTER TABLE tournament_registration ADD checked_in_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE draft_team DROP tie_group');
        $this->addSql('ALTER TABLE draft_team DROP is_ready');
        $this->addSql('ALTER TABLE tournament DROP checkin_opens_at');
        $this->addSql('ALTER TABLE tournament DROP checkin_deadline');
        $this->addSql('ALTER TABLE tournament DROP draft_lobby_phase');
        $this->addSql('ALTER TABLE tournament DROP roll_deadline');
        $this->addSql('ALTER TABLE tournament_registration DROP checkin_status');
        $this->addSql('ALTER TABLE tournament_registration DROP checked_in_at');
    }
}
