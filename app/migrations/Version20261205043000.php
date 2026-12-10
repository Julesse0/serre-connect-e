<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261205043000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute la révocation des actionneurs enregistrés.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE actuator ADD revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE actuator DROP revoked_at');
    }
}
