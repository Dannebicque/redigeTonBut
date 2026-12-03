<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Entity\Annee;
use App\Entity\ApcApprentissageCritique;
use App\Entity\ApcCompetence;
use App\Entity\ApcCompetenceSemestre;
use App\Entity\ApcNiveau;
use App\Entity\ApcParcours;
use App\Entity\ApcRessource;
use App\Entity\ApcRessourceApprentissageCritique;
use App\Entity\ApcRessourceCompetence;
use App\Entity\ApcSae;
use App\Entity\ApcSaeApprentissageCritique;
use App\Entity\ApcSaeCompetence;
use App\Entity\ApcSaeRessource;
use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationSnapshot;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\HtmlStaticGenerator;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Generator\SchemaOrgJsonLdGenerator;
use App\Publication\Generator\SeoMetadataGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Service\SafeContentRenderer;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\ExportBundleValidator;
use App\Publication\Validator\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

final class HtmlStaticSiteGeneratorTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/orebut_html_test_' . bin2hex(random_bytes(5));
        (new Filesystem())->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempDir);
    }

    public function testSafeContentRendererStripsXssAndKeepsSafeMarkdown(): void
    {
        $renderer = new SafeContentRenderer();

        $raw = "Objectif **pédagogique**\n\n- Point 1\n- [Lien sûr](https://www.iut.fr)\n\n<script>alert('xss')</script><img src=x onerror=\"alert(1)\"><a href=\"javascript:alert(2)\">clic</a>";
        $rendered = $renderer->render($raw);

        self::assertStringContainsString('<strong>pédagogique</strong>', $rendered);
        self::assertStringContainsString('https://www.iut.fr', $rendered);
        self::assertStringNotContainsString('<script', $rendered);
        self::assertStringNotContainsString('onerror', $rendered);
        self::assertStringNotContainsString('javascript:', $rendered);
    }

    public function testPrivateAdminPreviewHtmlBuildPassesExportBundleValidator(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $schemaDir = $projectDir . '/config/publication/schemas';
        $baseUrl = 'https://programmes.iut.fr';

        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $normalizer = new ProgrammeSnapshotNormalizer($slugResolver, $idFactory);
        $hydrator = new SnapshotHydrator();
        $transitionResolver = new TransitionPolicyResolver();
        $schemaValidator = new JsonSchemaValidator($schemaDir);
        $jsonGen = new JsonPublicationGenerator($hydrator, $slugResolver, $schemaValidator, $baseUrl);
        $catalogueGen = new CatalogueJsonGenerator($slugResolver, $idFactory, $transitionResolver, $schemaValidator, $baseUrl);
        $renderer = new SafeContentRenderer();
        $schemaOrgGen = new SchemaOrgJsonLdGenerator($hydrator, $slugResolver, $renderer, $baseUrl);
        $seoGen = new SeoMetadataGenerator($renderer, $baseUrl);
        $twig = new Environment(new FilesystemLoader($projectDir . '/templates'), ['strict_variables' => true]);

        $htmlGen = new HtmlStaticGenerator(
            twig: $twig,
            snapshotHydrator: $hydrator,
            contentRenderer: $renderer,
            seoGenerator: $seoGen,
            publicBaseUrl: $baseUrl,
            schemaDir: $schemaDir,
            projectDir: $projectDir,
        );

        $pub2027 = $this->createPublication('MLT', 'Management de la Logistique et des Transports', 2027, $normalizer, $slugResolver, $transitionResolver);
        $versionDir = sprintf('%s/%s/%d', $this->tempDir, $pub2027->getSpecialiteSlug(), $pub2027->getVersionAnnee());

        $jsonRes = $jsonGen->generateProgrammeJsonFiles($pub2027, $versionDir);
        $schemaOrgArtefact = $schemaOrgGen->generateProgramme($pub2027, $versionDir);
        $manifestSha = $jsonGen->writeManifest($pub2027, $versionDir, [...$jsonRes['artefacts'], $schemaOrgArtefact]);
        $checksums = $jsonRes['checksums'];
        $checksums[$schemaOrgArtefact['path']] = $schemaOrgArtefact['sha256'];
        $checksums['manifest.json'] = $manifestSha;
        $pub2027->setFilesChecksums($checksums);
        $pub2027->setManifestSha256($manifestSha);

        $catalogueGen->generate([$pub2027], $this->tempDir);
        $schemaOrgGen->generateCatalogue([$pub2027], $this->tempDir);

        $result = $htmlGen->generateProgrammeHtmlPages($pub2027, $this->tempDir, [
            'url_prefix' => '/administration/publication/uuid/preview',
            'is_preview' => true,
        ]);

        self::assertGreaterThan(5, $result['html_files_count']);

        $bundleValidator = new ExportBundleValidator($schemaValidator);
        self::assertSame([], $bundleValidator->validate($this->tempDir));

        $overview2027 = (string) file_get_contents($this->tempDir . '/mlt/2027/index.html');
        self::assertStringContainsString('noindex, nofollow', $overview2027);
        self::assertStringContainsString('programme.schemaorg.jsonld', $overview2027);
        self::assertStringContainsString('EducationalOccupationalProgram', $overview2027);
        self::assertStringNotContainsString('alert(', $overview2027);
        self::assertStringNotContainsString('SECRET_COMMENTAIRE_PRIVE', $overview2027);

        $ressourceHtml = (string) file_get_contents($this->tempDir . '/mlt/2027/ressources/s1-r1.01.html');
        self::assertStringContainsString('"@type":"Course"', $ressourceHtml);
        self::assertStringNotContainsString('<script>alert', $ressourceHtml);
        self::assertStringNotContainsString('R1.99', $ressourceHtml);
    }

    public function testExportBundleValidatorDetectsMissingFilesInvalidJsonLdAndLeaks(): void
    {
        $projectDir = dirname(__DIR__, 2);
        $schemaValidator = new JsonSchemaValidator($projectDir . '/config/publication/schemas');
        $validator = new ExportBundleValidator($schemaValidator);

        $badDir = $this->tempDir . '/bad_bundle';
        $fs = new Filesystem();
        $fs->mkdir([$badDir . '/schemas', $badDir . '/mmi/2027']);

        file_put_contents($badDir . '/catalogue.json', '{}');
        file_put_contents($badDir . '/catalogue.schemaorg.jsonld', '{"@context":"https://example.org","@graph":[]}');
        file_put_contents($badDir . '/mmi/2027/programme.md', "Contenu avec SECRET_COMMENTAIRE_PRIVE\n");

        foreach (['programme.schema.json', 'catalogue.schema.json', 'manifest.schema.json'] as $schemaFile) {
            $fs->copy($projectDir . '/config/publication/schemas/' . $schemaFile, $badDir . '/schemas/' . $schemaFile);
        }

        $errors = $validator->validate($badDir, requireLlmsTxt: true);
        $joined = implode("\n", $errors);

        self::assertStringContainsString('llms.txt', $joined);
        self::assertStringContainsString('catalogue.json', $joined);
        self::assertStringContainsString('@context doit valoir "https://schema.org"', $joined);
        self::assertStringContainsString('@graph doit être une liste non vide', $joined);
        self::assertStringContainsString('SECRET_COMMENTAIRE_PRIVE', $joined);
    }

    private function createPublication(
        string $sigle,
        string $libelle,
        int $anneeVersion,
        ProgrammeSnapshotNormalizer $normalizer,
        SpecialiteSlugResolver $slugResolver,
        TransitionPolicyResolver $transitionResolver,
    ): ProgrammePublication {
        $dept = (new Departement())
            ->setSigle($sigle)
            ->setNumeroAnnexe(25)
            ->setTypeDepartement(Departement::TERTIAIRE)
            ->setTypeStructure(Departement::TYPE2);
        $dept->setLibelle($libelle);

        $version = (new Version($dept))
            ->setAnnee($anneeVersion)
            ->setLibelle('Programme ' . $anneeVersion)
            ->setTextePresentation('Présentation officielle **BUT** <script>alert(1)</script>.')
            ->setAltBut1(0.0)
            ->setAltBut2(0.0)
            ->setAltBut3(0.0);

        $parcours = (new ApcParcours($version))
            ->setCode('LOG')
            ->setLibelle('Logistique globale')
            ->setOrdre(1)
            ->setNumeroIdentifiant(1)
            ->setCouleur('#0b2e59')
            ->setDispense(true);
        $version->addApcParcour($parcours);

        $annee = new Annee();
        $annee->setOrdre(1);
        $annee->setLibelle('BUT1');
        $annee->setLibelleLong('LP-BUT 1');
        $version->addAnnee($annee);

        $comp = (new ApcCompetence($version))
            ->setNumero(1)
            ->setNumeroIdentifiant(1)
            ->setNomCourt('Piloter')
            ->setLibelle('Piloter la chaîne logistique')
            ->setCouleur('c1');
        $version->addApcCompetence($comp);

        $niveau = (new ApcNiveau($comp))
            ->setOrdre(1)
            ->setAnnee($annee)
            ->setLibelle('Comprendre les flux');
        $comp->addApcNiveau($niveau);

        $ac = (new ApcApprentissageCritique($niveau))
            ->setCode('AC11.01')
            ->setOrdre(1)
            ->setLibelle('Identifier les maillons');
        $niveau->addApcApprentissageCritique($ac);

        $sem = new Semestre();
        $sem->setLibelle('S1');
        $sem->setOrdreLmd(1);
        $sem->setOrdreAnnee(1);
        $sem->setNbHeuresRessourceSae(380);
        $sem->setNbHeuresProjet(80);
        $sem->setPourcentageAdaptationLocale(33);
        $sem->setNbHeuresEnseignementLocale(120);
        $annee->addSemestre($sem);
        $sem->addApcCompetenceSemestre((new ApcCompetenceSemestre())->setCompetence($comp)->setSemestre($sem)->setECTS(6.0));

        $res = new ApcRessource();
        $res->setSemestre($sem);
        $res->setCodeMatiere('R1.01');
        $res->setLibelle('Introduction logistique');
        $res->setLibelleCourt('Intro logistique');
        $res->setOrdre(1);
        $res->setficheAdaptationLocale(false);
        $res->setDescription("Contenu public.\n<script>alert('xss')</script>");
        $res->setCommentaire('SECRET_COMMENTAIRE_PRIVE');
        $res->setHeuresTotales(20);
        $res->setTdPpn(10);
        $res->setTpPpn(10);
        $res->addApcRessourceCompetence((new ApcRessourceCompetence($res, $comp))->setCoefficient(1.0));
        $res->addApcRessourceApprentissageCritique(new ApcRessourceApprentissageCritique($res, $ac));
        $sem->addApcRessource($res);

        $resLocal = new ApcRessource();
        $resLocal->setSemestre($sem);
        $resLocal->setCodeMatiere('R1.99');
        $resLocal->setLibelle('Ressource locale');
        $resLocal->setOrdre(2);
        $resLocal->setficheAdaptationLocale(true);
        $sem->addApcRessource($resLocal);

        $sae = new ApcSae();
        $sae->setSemestre($sem);
        $sae->setCodeMatiere('SAÉ 1.01');
        $sae->setLibelle('Étude de flux');
        $sae->setLibelleCourt('Étude de flux');
        $sae->setOrdre(1);
        $sae->setFicheAdaptationLocale(false);
        $sae->setDescription('Description SAÉ.');
        $sae->setObjectifs('Objectifs SAÉ.');
        $sae->setProjetPpn(20);
        $sae->addApcSaeCompetence((new ApcSaeCompetence($sae, $comp))->setCoefficient(2.0));
        $sae->addApcSaeApprentissageCritique(new ApcSaeApprentissageCritique($sae, $ac));
        $sr = new ApcSaeRessource($sae, $res);
        $sae->addApcSaeRessource($sr);
        $res->getApcSaeRessources()->add($sr);
        $sem->addApcSae($sae);

        $dto = $normalizer->normalize($version);
        $snapshot = new PublicationSnapshot(PublishedProgrammeDto::SCHEMA_VERSION, $dto->toCanonicalJson());
        $transition = $transitionResolver->resolveForVersion($anneeVersion);

        $pub = new ProgrammePublication(
            departement: $dept,
            version: $version,
            specialiteSlug: $slugResolver->resolveCanonicalSlug($dept, $anneeVersion),
            versionAnnee: $anneeVersion,
            revision: 1,
            firstAcademicYear: $transition['first_academic_year'],
            lastAcademicYear: $transition['last_academic_year'],
            transitionRules: $transition['regles_transitoires'],
            availableFormats: array_map(static fn (PublicationFormat $f): string => $f->value, PublicationFormat::defaultAll()),
            snapshot: $snapshot,
        );
        $pub->markGenerated([], null);
        $pub->markValidated(null);
        $pub->markPublished(null);

        return $pub;
    }
}
