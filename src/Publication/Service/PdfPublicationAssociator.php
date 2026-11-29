<?php

declare(strict_types=1);

namespace App\Publication\Service;

use App\Entity\PdfDocument;
use App\Entity\Publication\ProgrammePublication;
use App\Pdf\Builder\ReferentielPdfPayloadBuilder;
use App\Pdf\PdfSourceType;
use App\Publication\Enum\PdfOfficialStatus;
use App\Publication\Enum\PublicationFormat;
use App\Repository\PdfDocumentRepository;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Associe un PDF issu du système existant (`PdfDocument`) ou un PDF réglementaire validé
 * à une publication, en le copiant de manière immuable dans le coffre-fort du snapshot.
 * Ne modifie ni `PdfManager` ni `PdfCallbackController`.
 */
final class PdfPublicationAssociator
{
    private readonly Filesystem $filesystem;

    public function __construct(
        private readonly PdfDocumentRepository $pdfDocumentRepository,
    ) {
        $this->filesystem = new Filesystem();
    }

    /**
     * Recherche un `PdfDocument` prêt (`referentiel` / `export_latex_complet`) pour la `Version`
     * associée, le copie dans `$vaultDir/programme.pdf` et met à jour les métadonnées de la publication.
     *
     * @return ?array{path: string, media_type: string, sha256: string, bytes: int}
     */
    public function associateFromReadyPdfDocument(
        ProgrammePublication $publication,
        string $vaultDir,
        PdfOfficialStatus $officialStatus = PdfOfficialStatus::GENERATED_INFORMATIVE,
    ): ?array {
        $versionId = $publication->getVersion()->getId();
        if ($versionId === null) {
            return null;
        }

        $pdfDocument = $this->pdfDocumentRepository->findOneByIdentity(
            PdfSourceType::REFERENTIEL->value,
            (string) $versionId,
            ReferentielPdfPayloadBuilder::DOCUMENT_KEY_COMPLETE
        );

        if (!$pdfDocument instanceof PdfDocument || !$pdfDocument->isReady()) {
            return null;
        }

        $sourcePath = $pdfDocument->getCurrentFilePath();
        if ($sourcePath === null || !is_file($sourcePath)) {
            return null;
        }

        $sha256 = hash_file('sha256', $sourcePath);
        if ($sha256 === false) {
            throw new \RuntimeException(sprintf('Impossible de calculer l\'empreinte SHA-256 de %s.', $sourcePath));
        }

        $expectedDocSha = $pdfDocument->getCurrentFileSha256();
        if ($expectedDocSha !== null && !hash_equals($expectedDocSha, $sha256)) {
            throw new \RuntimeException(sprintf(
                'Empreinte SHA-256 incohérente pour PdfDocument %s (attendu %s, obtenu %s).',
                (string) $pdfDocument->getId(),
                $expectedDocSha,
                $sha256
            ));
        }

        $this->filesystem->mkdir($vaultDir);
        $destPath = rtrim($vaultDir, '/') . '/programme.pdf';
        $this->filesystem->copy($sourcePath, $destPath, true);

        $publication->attachPdf($pdfDocument, 'programme.pdf', $sha256, $officialStatus);
        $this->ensurePdfFormatListed($publication);

        return [
            'path' => 'programme.pdf',
            'media_type' => 'application/pdf',
            'sha256' => $sha256,
            'bytes' => (int) (filesize($destPath) ?: 0),
        ];
    }

    /**
     * Associe manuellement un fichier PDF validé réglementairement (ou externe) à la publication.
     *
     * @return array{path: string, media_type: string, sha256: string, bytes: int}
     */
    public function associateFromFile(
        ProgrammePublication $publication,
        string $sourcePdfPath,
        string $vaultDir,
        PdfOfficialStatus $officialStatus = PdfOfficialStatus::REGULATORY_VALIDATED,
    ): array {
        if (!is_file($sourcePdfPath) || !is_readable($sourcePdfPath)) {
            throw new \InvalidArgumentException(sprintf('Le fichier PDF source "%s" est introuvable ou illisible.', $sourcePdfPath));
        }

        $header = file_get_contents($sourcePdfPath, false, null, 0, 5);
        if ($header === false || !str_starts_with($header, '%PDF-')) {
            throw new \InvalidArgumentException(sprintf('Le fichier "%s" n\'est pas un document PDF valide.', $sourcePdfPath));
        }

        $sha256 = hash_file('sha256', $sourcePdfPath);
        if ($sha256 === false) {
            throw new \RuntimeException(sprintf('Impossible de calculer l\'empreinte SHA-256 de %s.', $sourcePdfPath));
        }

        $this->filesystem->mkdir($vaultDir);
        $destPath = rtrim($vaultDir, '/') . '/programme.pdf';
        $this->filesystem->copy($sourcePdfPath, $destPath, true);

        $publication->attachPdf(null, 'programme.pdf', $sha256, $officialStatus);
        $this->ensurePdfFormatListed($publication);

        return [
            'path' => 'programme.pdf',
            'media_type' => 'application/pdf',
            'sha256' => $sha256,
            'bytes' => (int) (filesize($destPath) ?: 0),
        ];
    }

    /**
     * Copie le PDF immuable du coffre-fort vers un répertoire cible de publication statique,
     * en vérifiant son empreinte SHA-256 enregistrée.
     *
     * @return ?array{path: string, media_type: string, sha256: string, bytes: int}
     */
    public function copyVaultPdfToTarget(
        ProgrammePublication $publication,
        string $vaultDir,
        string $targetVersionDir,
    ): ?array {
        $relPath = $publication->getPdfRelativePath();
        $expectedSha = $publication->getPdfSha256();
        if ($relPath === null || $expectedSha === null) {
            return null;
        }

        $vaultPdf = rtrim($vaultDir, '/') . '/' . ltrim($relPath, '/');
        if (!is_file($vaultPdf)) {
            return null;
        }

        $actualSha = hash_file('sha256', $vaultPdf);
        if ($actualSha === false || !hash_equals($expectedSha, $actualSha)) {
            throw new \RuntimeException(sprintf(
                'Le PDF archivé "%s" ne correspond plus à son empreinte SHA-256 (%s).',
                $vaultPdf,
                $expectedSha
            ));
        }

        $this->filesystem->mkdir($targetVersionDir);
        $destPath = rtrim($targetVersionDir, '/') . '/programme.pdf';
        $this->filesystem->copy($vaultPdf, $destPath, true);

        return [
            'path' => 'programme.pdf',
            'media_type' => 'application/pdf',
            'sha256' => $actualSha,
            'bytes' => (int) (filesize($destPath) ?: 0),
        ];
    }

    private function ensurePdfFormatListed(ProgrammePublication $publication): void
    {
        $formats = $publication->getAvailableFormats();
        if (!in_array(PublicationFormat::PDF->value, $formats, true)) {
            $formats[] = PublicationFormat::PDF->value;
            $publication->setAvailableFormats($formats);
        }
    }
}
