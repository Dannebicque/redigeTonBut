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
use App\Publication\Generator\RobotsTxtGenerator;
use App\Publication\Generator\SeoMetadataGenerator;
use App\Publication\Generator\SitemapXmlGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Service\SafeContentRenderer;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\JsonSchemaValidator;
use App\Publication\Validator\StaticSiteIntegrityValidator;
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

    public function testRobotsTxtReflectsConfigurableAiPolicies(): void
    {
        $permissive = (new RobotsTxtGenerator('https://programmes.iut.fr', true, true))->buildContent();
        self::assertStringContainsString("User-agent: GPTBot\nAllow: /", $permissive);
        self::assertStringContainsString("User-agent: OAI-SearchBot\nAllow: /", $permissive);
        self::assertStringContainsString('Sitemap: https://programmes.iut.fr/sitemap.xml', $permissive);

        $noTraining = (new RobotsTxtGenerator('https://programmes.iut.fr', true, false))->buildContent();
        self::assertStringContainsString("User-agent: OAI-SearchBot\nAllow: /", $noTraining);
        self::assertStringContainsString("User-agent: GPTBot\nDisallow: /", $noTraining);
        self::assertStringContainsString("User-agent: ClaudeBot\nDisallow: /", $noTraining);
    }

    public function testFullStaticHtmlBuildPassesIntegrityValidatorWithAliasesAndJsonLd(): void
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
        $seoGen = new SeoMetadataGenerator($renderer, $baseUrl);
        $sitemapGen = new SitemapXmlGenerator($baseUrl);
        $robotsGen = new RobotsTxtGenerator($baseUrl, true, true);
        $twig = new Environment(new FilesystemLoader($projectDir . '/templates'), ['strict_variables' => true]);

        $htmlGen = new HtmlStaticGenerator(
            twig: $twig,
            snapshotHydrator: $hydrator,
            slugResolver: $slugResolver,
            transitionPolicyResolver: $transitionResolver,
            contentRenderer: $renderer,
            seoGenerator: $seoGen,
            sitemapGenerator: $sitemapGen,
            robotsGenerator: $robotsGen,
            publicBaseUrl: $baseUrl,
            schemaDir: $schemaDir,
            projectDir: $projectDir,
        );

        $pub2021 = $this->createPublication('MLT', 'Management de la Logistique et des Transports', 2021, $normalizer, $slugResolver, $transitionResolver);
        $pub2027 = $this->createPublication('MLT', 'Management de la Logistique et des Transports', 2027, $normalizer, $slugResolver, $transitionResolver);

        // JSON d'abord (comme dans le pipeline de build complet) pour que les liens de téléchargement soient détectés
        foreach ([$pub2021, $pub2027] as $pub) {
            $versionDir = sprintf('%s/%s/%d', $this->tempDir, $pub->getSpecialiteSlug(), $pub->getVersionAnnee());
            $res = $jsonGen->generateProgrammeJsonFiles($pub, $versionDir);
            $pub->setFilesChecksums($res['checksums']);
            $pub->setManifestSha256($res['manifest_sha256']);
        }
        $catalogueGen->generate([$pub2021, $pub2027], $this->tempDir);

        $result = $htmlGen->generateFullSite([$pub2021, $pub2027], $this->tempDir);

        self::assertGreaterThan(15, $result['html_files_count']);
        self::assertSame('/mlt/', $result['alias_redirects']['/glt/']);
        self::assertSame('/glt/2021/', $result['alias_redirects']['/mlt/2021/']);
        self::assertSame('/mlt/2027/', $result['alias_redirects']['/glt/2027/']);

        // Validation d'intégrité complète (DOM, JSON-LD, liens cassés, marqueurs privés)
        $integrityValidator = new StaticSiteIntegrityValidator();
        $errors = $integrityValidator->validate($this->tempDir);
        self::assertSame([], $errors);

        // Vérification spécifique du contenu HTML généré
        $overview2021 = (string) file_get_contents($this->tempDir . '/glt/2021/index.html');
        self::assertStringContainsString('EducationalOccupationalProgram', $overview2021);
        self::assertStringContainsString('Version antérieure / en extinction', $overview2021);
        self::assertStringContainsString('/mlt/2027/', $overview2021);
        self::assertStringNotContainsString('alert(', $overview2021);
        self::assertStringNotContainsString('SECRET_COMMENTAIRE_PRIVE', $overview2021);

        $ressourceHtml = (string) file_get_contents($this->tempDir . '/mlt/2027/ressources/s1-r1.01.html');
        self::assertStringContainsString('"@type":"Course"', $ressourceHtml);
        self::assertStringNotContainsString('<script>alert', $ressourceHtml);
        self::assertStringNotContainsString('R1.99', $ressourceHtml);
    }

    public function testStaticSiteIntegrityValidatorDetectsRgaaViolations(): void
    {
        $badSiteDir = $this->tempDir . '/bad_site';
        $fs = new Filesystem();
        $fs->mkdir([$badSiteDir . '/specialites', $badSiteDir . '/documentation', $badSiteDir . '/schemas', $badSiteDir . '/assets']);

        foreach (['specialites/index.html', 'documentation/index.html', 'schemas/index.html'] as $stub) {
            file_put_contents(
                $badSiteDir . '/' . $stub,
                '<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Stub</title><meta name="description" content="Stub"><link rel="canonical" href="https://programmes.iut.fr/' . $stub . '"></head><body><nav><a href="/">Accueil</a></nav><main><h1>Stub</h1></main></body></html>'
            );
        }
        file_put_contents($badSiteDir . '/robots.txt', "User-agent: *\nAllow: /\n");
        file_put_contents($badSiteDir . '/sitemap.xml', '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>');
        file_put_contents($badSiteDir . '/catalogue.json', '{}');
        file_put_contents($badSiteDir . '/assets/publication.css', 'body{}');

        // Page d'accueil intentionnellement non conforme RGAA
        file_put_contents(
            $badSiteDir . '/index.html',
            '<!DOCTYPE html><html><head><title>Accueil</title><meta name="description" content="Desc"><link rel="canonical" href="https://programmes.iut.fr/"></head><body><nav><a href="/">Accueil</a></nav><main><h1>Un</h1><h3>Saut</h3><img src="/assets/publication.css"><table><thead><tr><th>Col</th></tr></thead></table></main></body></html>'
        );

        $errors = (new StaticSiteIntegrityValidator())->validate($badSiteDir);
        $joined = implode("\n", $errors);

        self::assertStringContainsString('attribut <html lang="fr">', $joined);
        self::assertStringContainsString('<meta name="viewport">', $joined);
        self::assertStringContainsString('saut de niveau de titre (<h1', $joined);
        self::assertStringContainsString('image(s) sans attribut alt', $joined);
        self::assertStringContainsString('sans <caption> non vide', $joined);
        self::assertStringContainsString('sans attribut scope valide', $joined);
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
            availableFormats: [PublicationFormat::JSON->value, PublicationFormat::HTML->value],
            snapshot: $snapshot,
        );
        $pub->markGenerated([], null);
        $pub->markValidated(null);
        $pub->markPublished(null);

        return $pub;
    }
}
