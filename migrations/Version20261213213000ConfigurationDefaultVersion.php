<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213213000ConfigurationDefaultVersion extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création de la table configuration et initialisation de l\'année PN par défaut (2021/2027).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE configuration (id INT AUTO_INCREMENT NOT NULL, cle VARCHAR(100) NOT NULL, valeur VARCHAR(255) NOT NULL, libelle VARCHAR(255) DEFAULT NULL, description LONGTEXT DEFAULT NULL, updated_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\', UNIQUE INDEX UNIQ_A5E2A5D74142E729 (cle), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql("INSERT INTO configuration (cle, valeur, libelle, description, updated_at) VALUES ('default_version_pn', '2021', 'Année PN par défaut', 'Année du programme national utilisée par défaut à l\\'ouverture de session (2021 ou 2027).', NOW())");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE configuration');
    }
}
