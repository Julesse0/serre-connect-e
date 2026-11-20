<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * S8 — contrôle d'accès objet (BOLA, API1) : chaque serre appartient désormais à un maraîcher
 * (`owner_id`, la revendication `sub` de son jeton). Il n'existe pas encore de données en production ;
 * la colonne est donc ajoutée directement en NOT NULL sans valeur de repli.
 */
final class Version20261120133806 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Ajoute le propriétaire (owner_id) d'une serre, utilisé pour le contrôle d'accès objet (BOLA).";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE greenhouse ADD owner_id VARCHAR(190) NOT NULL');
        $this->addSql('CREATE INDEX idx_greenhouse_owner ON greenhouse (owner_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_greenhouse_owner');
        $this->addSql('ALTER TABLE greenhouse DROP owner_id');
    }
}
