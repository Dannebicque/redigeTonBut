<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129130000PublicationModule extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Création des tables du module de publication ouverte des programmes nationaux (publication_*) et matrice de transition 2021/2027.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("CREATE TABLE publication_snapshot (id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)', schema_version VARCHAR(20) NOT NULL, payload_json LONGTEXT NOT NULL, payload_sha256 VARCHAR(64) NOT NULL, payload_bytes INT NOT NULL, created_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE publication_programme (id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)', departement_id INT NOT NULL, version_id INT NOT NULL, pdf_document_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)', supersedes_publication_id BINARY(16) DEFAULT NULL COMMENT '(DC2Type:uuid)', snapshot_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)', specialite_slug VARCHAR(64) NOT NULL, version_annee INT NOT NULL, revision INT NOT NULL, status VARCHAR(30) NOT NULL, is_current_for_version TINYINT(1) DEFAULT 0 NOT NULL, generated_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', validated_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', published_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', withdrawn_at DATETIME DEFAULT NULL COMMENT '(DC2Type:datetime_immutable)', generated_by_user_id INT DEFAULT NULL, validated_by_user_id INT DEFAULT NULL, published_by_user_id INT DEFAULT NULL, withdrawn_by_user_id INT DEFAULT NULL, first_academic_year INT NOT NULL, last_academic_year INT DEFAULT NULL, transition_rules JSON NOT NULL, regulatory_reference VARCHAR(255) DEFAULT NULL, official_source_url VARCHAR(500) DEFAULT NULL, available_formats JSON NOT NULL, files_checksums JSON NOT NULL, snapshot_sha256 VARCHAR(64) NOT NULL, manifest_sha256 VARCHAR(64) DEFAULT NULL, pdf_relative_path VARCHAR(255) DEFAULT NULL, pdf_sha256 VARCHAR(64) DEFAULT NULL, pdf_official_status VARCHAR(30) NOT NULL, withdrawal_reason LONGTEXT DEFAULT NULL, last_error_message LONGTEXT DEFAULT NULL, INDEX IDX_219FBF68CCF9E01E (departement_id), INDEX IDX_219FBF684BBC2705 (version_id), INDEX IDX_219FBF68CBFD05C (pdf_document_id), INDEX IDX_219FBF68988B8F01 (supersedes_publication_id), UNIQUE INDEX UNIQ_219FBF687B39395E (snapshot_id), INDEX idx_pub_status_current (status, is_current_for_version), UNIQUE INDEX uniq_pub_dept_annee_rev (departement_id, version_annee, revision), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE publication_transition_policy (id INT AUTO_INCREMENT NOT NULL, academic_year INT NOT NULL, but_year INT NOT NULL, target_version_annee INT NOT NULL, label VARCHAR(255) DEFAULT NULL, is_active TINYINT(1) DEFAULT 1 NOT NULL, UNIQUE INDEX uniq_pub_transition_year_but (academic_year, but_year), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");
        $this->addSql("CREATE TABLE publication_event (id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)', publication_id BINARY(16) NOT NULL COMMENT '(DC2Type:uuid)', action VARCHAR(50) NOT NULL, previous_status VARCHAR(30) DEFAULT NULL, new_status VARCHAR(30) DEFAULT NULL, actor_user_id INT DEFAULT NULL, actor_email_snapshot VARCHAR(180) DEFAULT NULL, occurred_at DATETIME NOT NULL COMMENT '(DC2Type:datetime_immutable)', context JSON NOT NULL, error_message LONGTEXT DEFAULT NULL, INDEX IDX_DE704C2B38B217A7 (publication_id), INDEX idx_pub_event_pub_date (publication_id, occurred_at), PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB");

        $this->addSql('ALTER TABLE publication_programme ADD CONSTRAINT FK_219FBF68CCF9E01E FOREIGN KEY (departement_id) REFERENCES departement (id)');
        $this->addSql('ALTER TABLE publication_programme ADD CONSTRAINT FK_219FBF684BBC2705 FOREIGN KEY (version_id) REFERENCES version (id)');
        $this->addSql('ALTER TABLE publication_programme ADD CONSTRAINT FK_219FBF68CBFD05C FOREIGN KEY (pdf_document_id) REFERENCES pdf_document (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE publication_programme ADD CONSTRAINT FK_219FBF68988B8F01 FOREIGN KEY (supersedes_publication_id) REFERENCES publication_programme (id) ON DELETE SET NULL');
        $this->addSql('ALTER TABLE publication_programme ADD CONSTRAINT FK_219FBF687B39395E FOREIGN KEY (snapshot_id) REFERENCES publication_snapshot (id)');
        $this->addSql('ALTER TABLE publication_event ADD CONSTRAINT FK_DE704C2B38B217A7 FOREIGN KEY (publication_id) REFERENCES publication_programme (id) ON DELETE CASCADE');

        $this->addSql("INSERT INTO publication_transition_policy (academic_year, but_year, target_version_annee, label, is_active) VALUES
            (2026, 1, 2021, 'Rentrée 2026 — BUT 1 sous PN 2021', 1),
            (2026, 2, 2021, 'Rentrée 2026 — BUT 2 sous PN 2021', 1),
            (2026, 3, 2021, 'Rentrée 2026 — BUT 3 sous PN 2021', 1),
            (2027, 1, 2027, 'Rentrée 2027 — BUT 1 bascule sur PN 2027', 1),
            (2027, 2, 2021, 'Rentrée 2027 — BUT 2 reste sous PN 2021', 1),
            (2027, 3, 2021, 'Rentrée 2027 — BUT 3 reste sous PN 2021', 1),
            (2028, 1, 2027, 'Rentrée 2028 — BUT 1 sous PN 2027', 1),
            (2028, 2, 2027, 'Rentrée 2028 — BUT 2 bascule sur PN 2027', 1),
            (2028, 3, 2021, 'Rentrée 2028 — BUT 3 reste sous PN 2021 (dernière cohorte)', 1),
            (2029, 1, 2027, 'Rentrée 2029 — BUT 1 sous PN 2027', 1),
            (2029, 2, 2027, 'Rentrée 2029 — BUT 2 sous PN 2027', 1),
            (2029, 3, 2027, 'Rentrée 2029 — BUT 3 bascule sur PN 2027 (généralisation complète)', 1)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE publication_event DROP FOREIGN KEY FK_DE704C2B38B217A7');
        $this->addSql('ALTER TABLE publication_programme DROP FOREIGN KEY FK_219FBF68CCF9E01E');
        $this->addSql('ALTER TABLE publication_programme DROP FOREIGN KEY FK_219FBF684BBC2705');
        $this->addSql('ALTER TABLE publication_programme DROP FOREIGN KEY FK_219FBF68CBFD05C');
        $this->addSql('ALTER TABLE publication_programme DROP FOREIGN KEY FK_219FBF68988B8F01');
        $this->addSql('ALTER TABLE publication_programme DROP FOREIGN KEY FK_219FBF687B39395E');
        $this->addSql('DROP TABLE publication_event');
        $this->addSql('DROP TABLE publication_programme');
        $this->addSql('DROP TABLE publication_snapshot');
        $this->addSql('DROP TABLE publication_transition_policy');
    }
}
