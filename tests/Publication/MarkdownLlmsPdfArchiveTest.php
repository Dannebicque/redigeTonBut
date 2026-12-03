<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Entity\Annee;
use App\Entity\ApcCompetence;
use App\Entity\ApcNiveau;
use App\Entity\ApcRessource;
use App\Entity\Departement;
use App\Entity\PdfDocument;
use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationSnapshot;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Pdf\Builder\ReferentielPdfPayloadBuilder;
use App\Pdf\PdfSourceType;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PdfOfficialStatus;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Generator\LlmsTxtGenerator;
use App\Publication\Generator\MarkdownPublicationGenerator;
use App\Publication\Generator\PublicationArchiveBuilder;
use App\Publication\Generator\SchemaOrgJsonLdGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Service\PdfPublicationAssociator;
use App\Publication\Service\SafeContentRenderer;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\JsonSchemaValidator;
use App\Repository\PdfDocumentRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class MarkdownLlmsPdfArchiveTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/orebut_lot3_test_' . bin2hex(random_bytes(5));
        (new Filesystem())->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempDir);
    }

    public function testMarkdownLlmsPdfAndZipArchiveConsistency(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $baseUrl = 'https://programmes.iut.fr';
        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $normalizer = new ProgrammeSnapshotNormalizer($slugResolver, $idFactory);
        $hydrator = new SnapshotHydrator();
        $transitionResolver = new TransitionPolicyResolver();
        $twig = new Environment(new FilesystemLoader($projectDir . '/templates'), ['strict_variables' => true]);
        $schemaValidator = new JsonSchemaValidator($projectDir . '/config/publication/schemas');
        $jsonGen = new JsonPublicationGenerator($hydrator, $slugResolver, $schemaValidator, $baseUrl);
        $schemaOrgGen = new SchemaOrgJsonLdGenerator($hydrator, $slugResolver, new SafeContentRenderer(), $baseUrl);
        $mdGen = new MarkdownPublicationGenerator($twig, $hydrator, $baseUrl);
        $llmsGen = new LlmsTxtGenerator($slugResolver, $baseUrl);
        $zipBuilder = new PublicationArchiveBuilder();

        $pub = $this->createSamplePublication($normalizer, $slugResolver, $transitionResolver);
        $versionDir = $this->tempDir . '/mmi/2027';

        // 1. Génération JSON + Schema.org + Markdown
        $jsonRes = $jsonGen->generateProgrammeJsonFiles($pub, $versionDir);
        $schemaOrgRes = $schemaOrgGen->generateProgramme($pub, $versionDir);
        $mdRes = $mdGen->generate($pub, $versionDir);
        self::assertFileExists($versionDir . '/programme.md');
        self::assertFileExists($versionDir . '/programme.schemaorg.jsonld');
        $mdContent = (string) file_get_contents($versionDir . '/programme.md');

        // Cohérence front-matter & contenu Markdown sans encodage HTML
        self::assertStringContainsString('programme_id: "' . $pub->getSnapshot()->decodePayload()['id'] . '"', $mdContent);
        self::assertStringContainsString("# B.U.T. MMI — Métiers du Multimédia et de l'Internet (Programme national 2027)", $mdContent);
        self::assertStringContainsString('R1.01', $mdContent);
        self::assertStringNotContainsString('&#039;', $mdContent);
        self::assertStringNotContainsString('SECRET_COMMENTAIRE_PRIVE', $mdContent);
        self::assertStringNotContainsString('R1.99', $mdContent);

        // 2. Association PDF depuis PdfDocument prêt
        $sourcePdf = $this->tempDir . '/source_referentiel.pdf';
        file_put_contents($sourcePdf, "%PDF-1.4\n%Test OREBUT\n%%EOF\n");
        $pdfSha = (string) hash_file('sha256', $sourcePdf);

        $pdfDoc = new PdfDocument(
            PdfSourceType::REFERENTIEL->value,
            '42',
            ReferentielPdfPayloadBuilder::DOCUMENT_KEY_COMPLETE,
            [],
            hash('sha256', '{}')
        );
        $pdfDoc->markReady($sourcePdf, $pdfSha, hash('sha256', 'latex'));

        $pdfRepo = $this->createMock(PdfDocumentRepository::class);
        $pdfRepo->method('findOneByIdentity')->willReturn($pdfDoc);

        $associator = new PdfPublicationAssociator($pdfRepo);
        $pdfArtefact = $associator->associateFromReadyPdfDocument($pub, $versionDir, PdfOfficialStatus::GENERATED_INFORMATIVE);
        self::assertNotNull($pdfArtefact);
        self::assertSame($pdfSha, $pub->getPdfSha256());
        self::assertSame(PdfOfficialStatus::GENERATED_INFORMATIVE, $pub->getPdfOfficialStatus());
        self::assertFileExists($versionDir . '/programme.pdf');

        // Réécriture du manifeste avec tous les artefacts (JSON + Schema.org + MD + PDF)
        $allArtefacts = [...$jsonRes['artefacts'], $schemaOrgRes, $mdRes, $pdfArtefact];
        $jsonGen->writeManifest($pub, $versionDir, $allArtefacts);

        // 3. Archive ZIP autonome
        $zipRes = $zipBuilder->build($pub, $versionDir);
        self::assertSame('programme-mmi-2027.zip', $zipRes['filename']);
        self::assertFileExists($zipRes['path']);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($zipRes['path']) === true);
        self::assertNotFalse($zip->locateName('mmi-2027/manifest.json'));
        self::assertNotFalse($zip->locateName('mmi-2027/programme.json'));
        self::assertNotFalse($zip->locateName('mmi-2027/programme.schemaorg.jsonld'));
        self::assertNotFalse($zip->locateName('mmi-2027/programme.md'));
        self::assertNotFalse($zip->locateName('mmi-2027/programme.pdf'));
        $zip->close();

        // 4. llms.txt
        $llmsGen->write($this->tempDir, [$pub]);
        $llmsTxt = (string) file_get_contents($this->tempDir . '/llms.txt');
        self::assertStringContainsString('### B.U.T. MMI', $llmsTxt);
        self::assertStringContainsString('https://programmes.iut.fr/catalogue.schemaorg.jsonld', $llmsTxt);
        self::assertStringContainsString('https://programmes.iut.fr/orebut-publications-bundle.zip', $llmsTxt);
        self::assertStringContainsString('https://programmes.iut.fr/mmi/2027/programme.md', $llmsTxt);
        self::assertStringContainsString('https://programmes.iut.fr/mmi/2027/programme.json', $llmsTxt);
        self::assertStringContainsString('https://programmes.iut.fr/mmi/2027/programme.schemaorg.jsonld', $llmsTxt);
        self::assertStringContainsString('https://programmes.iut.fr/mmi/2027/programme-mmi-2027.zip', $llmsTxt);
        self::assertStringNotContainsString('/specialites/', $llmsTxt);
    }

    public function testAssociateFromFileValidatesPdfHeaderAndCopiesToTarget(): void
    {
        $pdfRepo = $this->createMock(PdfDocumentRepository::class);
        $associator = new PdfPublicationAssociator($pdfRepo);

        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $normalizer = new ProgrammeSnapshotNormalizer($slugResolver, $idFactory);
        $pub = $this->createSamplePublication($normalizer, $slugResolver, new TransitionPolicyResolver());

        $badFile = $this->tempDir . '/not_a_pdf.txt';
        file_put_contents($badFile, 'plain text');

        try {
            $associator->associateFromFile($pub, $badFile, $this->tempDir . '/vault');
            self::fail('Expected InvalidArgumentException for non-PDF file');
        } catch (\InvalidArgumentException) {
            // attendu
        }

        $goodPdf = $this->tempDir . '/official.pdf';
        file_put_contents($goodPdf, "%PDF-1.7\n%BOESR\n%%EOF\n");
        $vaultDir = $this->tempDir . '/vault';
        $artefact = $associator->associateFromFile($pub, $goodPdf, $vaultDir, PdfOfficialStatus::REGULATORY_VALIDATED);

        self::assertSame(PdfOfficialStatus::REGULATORY_VALIDATED, $pub->getPdfOfficialStatus());
        self::assertFileExists($vaultDir . '/programme.pdf');

        $targetDir = $this->tempDir . '/staging/mmi/2027';
        $copied = $associator->copyVaultPdfToTarget($pub, $vaultDir, $targetDir);
        self::assertNotNull($copied);
        self::assertSame($artefact['sha256'], $copied['sha256']);
        self::assertFileExists($targetDir . '/programme.pdf');
    }

    private function createSamplePublication(
        ProgrammeSnapshotNormalizer $normalizer,
        SpecialiteSlugResolver $slugResolver,
        TransitionPolicyResolver $transitionResolver,
    ): ProgrammePublication {
        $dept = (new Departement())
            ->setSigle('MMI')
            ->setNumeroAnnexe(19)
            ->setTypeDepartement(Departement::SECONDAIRE)
            ->setTypeStructure(Departement::TYPE2);
        $dept->setLibelle("Métiers du Multimédia et de l'Internet");

        $version = (new Version($dept))
            ->setAnnee(2027)
            ->setLibelle('Programme 2027')
            ->setTextePresentation("Présentation du B.U.T. d'aujourd'hui.")
            ->setAltBut1(0.0)
            ->setAltBut2(0.0)
            ->setAltBut3(0.0);
        $refId = new \ReflectionProperty(Version::class, 'id');
        $refId->setValue($version, 42);

        $annee = new Annee();
        $annee->setOrdre(1);
        $annee->setLibelle('BUT1');
        $annee->setLibelleLong('LP-BUT 1');
        $version->addAnnee($annee);

        $comp = (new ApcCompetence($version))
            ->setNumero(1)
            ->setNumeroIdentifiant(1)
            ->setNomCourt('Comprendre')
            ->setLibelle('Comprendre les écosystèmes')
            ->setCouleur('c1');
        $version->addApcCompetence($comp);

        $niv = (new ApcNiveau($comp))->setOrdre(1)->setAnnee($annee)->setLibelle('Analyser');
        $comp->addApcNiveau($niv);

        $sem = new Semestre();
        $sem->setLibelle('S1');
        $sem->setOrdreLmd(1);
        $sem->setOrdreAnnee(1);
        $sem->setNbHeuresRessourceSae(390);
        $sem->setNbHeuresProjet(90);
        $annee->addSemestre($sem);

        $res = new ApcRessource();
        $res->setSemestre($sem);
        $res->setCodeMatiere('R1.01');
        $res->setLibelle("Anglais & communication d'entreprise");
        $res->setOrdre(1);
        $res->setficheAdaptationLocale(false);
        $res->setDescription('Objectifs pédagogiques.');
        $res->setCommentaire('SECRET_COMMENTAIRE_PRIVE');
        $res->setHeuresTotales(20);
        $sem->addApcRessource($res);

        $resLocal = new ApcRessource();
        $resLocal->setSemestre($sem);
        $resLocal->setCodeMatiere('R1.99');
        $resLocal->setLibelle('Ressource locale');
        $resLocal->setOrdre(2);
        $resLocal->setficheAdaptationLocale(true);
        $sem->addApcRessource($resLocal);

        $dto = $normalizer->normalize($version);
        $snapshot = new PublicationSnapshot(PublishedProgrammeDto::SCHEMA_VERSION, $dto->toCanonicalJson());
        $transition = $transitionResolver->resolveForVersion(2027);

        $pub = new ProgrammePublication(
            departement: $dept,
            version: $version,
            specialiteSlug: $slugResolver->resolveCanonicalSlug($dept, 2027),
            versionAnnee: 2027,
            revision: 1,
            firstAcademicYear: $transition['first_academic_year'],
            lastAcademicYear: $transition['last_academic_year'],
            transitionRules: $transition['regles_transitoires'],
            availableFormats: [
                PublicationFormat::JSON->value,
                PublicationFormat::SCHEMAORG->value,
                PublicationFormat::MARKDOWN->value,
                PublicationFormat::PDF->value,
            ],
            snapshot: $snapshot,
        );
        $pub->markGenerated([], null);
        $pub->markValidated(null);
        $pub->markPublished(null);

        return $pub;
    }
}
