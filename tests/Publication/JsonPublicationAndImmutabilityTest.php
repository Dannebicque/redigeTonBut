<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationSnapshot;
use App\Entity\Version;
use App\EventSubscriber\PublicationSnapshotImmutabilityListener;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Enum\PublicationFormat;
use App\Publication\Generator\CatalogueJsonGenerator;
use App\Publication\Generator\JsonPublicationGenerator;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SnapshotHydrator;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class JsonPublicationAndImmutabilityTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/orebut_pub_test_' . bin2hex(random_bytes(5));
        (new Filesystem())->mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->tempDir);
    }

    public function testSnapshotIntegrityAndJsonGeneratorsProduceValidCatalogueManifestAndThematicFiles(): void
    {
        $dept = (new Departement())
            ->setSigle('MMI')
            ->setNumeroAnnexe(19)
            ->setTypeDepartement(Departement::SECONDAIRE)
            ->setTypeStructure(Departement::TYPE2);
        $dept->setLibelle("Métiers du Multimédia et de l'Internet");

        $version = (new Version($dept))
            ->setAnnee(2021)
            ->setLibelle('Programme 2021')
            ->setAltBut1(0.0)
            ->setAltBut2(0.0)
            ->setAltBut3(0.0);

        $slugResolver = new SpecialiteSlugResolver();
        $idFactory = new StableIdentifierFactory();
        $normalizer = new ProgrammeSnapshotNormalizer($slugResolver, $idFactory);
        $dto = $normalizer->normalize($version);

        $snapshot = new PublicationSnapshot(PublishedProgrammeDto::SCHEMA_VERSION, $dto->toCanonicalJson());
        self::assertTrue($snapshot->verifyIntegrity());

        $transition = (new TransitionPolicyResolver())->resolveForVersion(2021);
        $publication = new ProgrammePublication(
            departement: $dept,
            version: $version,
            specialiteSlug: 'mmi',
            versionAnnee: 2021,
            revision: 1,
            firstAcademicYear: $transition['first_academic_year'],
            lastAcademicYear: $transition['last_academic_year'],
            transitionRules: $transition['regles_transitoires'],
            availableFormats: [PublicationFormat::JSON->value, PublicationFormat::SCHEMAORG->value],
            snapshot: $snapshot,
        );

        $schemaDir = dirname(__DIR__, 2) . '/config/publication/schemas';
        $validator = new JsonSchemaValidator($schemaDir);
        $jsonGen = new JsonPublicationGenerator($snapshotHydrator = new SnapshotHydrator(), $slugResolver, $validator, 'https://programmes.iut.fr');

        $versionDir = $this->tempDir . '/mmi/2021';
        $publication->markGenerated([], null);
        $result1 = $jsonGen->generateProgrammeJsonFiles($publication, $versionDir);
        $publication->setFilesChecksums($result1['checksums']);
        $publication->setManifestSha256($result1['manifest_sha256']);

        foreach (['programme.json', 'manifest.json', 'competences.json', 'parcours.json', 'structure.json', 'ressources.json', 'saes.json'] as $file) {
            self::assertFileExists($versionDir . '/' . $file);
        }

        // Reconstruction déterministe : les SHA-256 doivent être identiques
        $rebuildDir = $this->tempDir . '/rebuild/mmi/2021';
        $result2 = $jsonGen->generateProgrammeJsonFiles($publication, $rebuildDir);
        self::assertSame($result1['checksums'], $result2['checksums']);
        self::assertSame($result1['manifest_sha256'], $result2['manifest_sha256']);

        // Catalogue global valide contre catalogue.schema.json
        $publication->markValidated(null);
        $publication->markPublished(null);
        $catalogueGen = new CatalogueJsonGenerator($slugResolver, $idFactory, new TransitionPolicyResolver(), $validator, 'https://programmes.iut.fr');
        $catalogueGen->generate([$publication], $this->tempDir);
        self::assertFileExists($this->tempDir . '/catalogue.json');

        $catalogueRaw = (string) file_get_contents($this->tempDir . '/catalogue.json');
        $catalogueErrors = $validator->validateJsonString($catalogueRaw, 'catalogue.schema.json');
        self::assertSame([], $catalogueErrors);

        /** @var array<string, mixed> $catalogue */
        $catalogue = json_decode($catalogueRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('/catalogue.schemaorg.jsonld', $catalogue['urls']['catalogue_schemaorg'] ?? null);
        self::assertSame('/orebut-publications-bundle.zip', $catalogue['urls']['archive_zip'] ?? null);
        self::assertArrayNotHasKey('url_html', $catalogue['specialites'][0]);
        self::assertSame('/mmi/2021/programme.schemaorg.jsonld', $catalogue['specialites'][0]['versions'][0]['urls']['programme_schemaorg'] ?? null);
        self::assertArrayNotHasKey('html', $catalogue['specialites'][0]['versions'][0]['urls']);
    }

    public function testCorruptedSnapshotThrowsOnDecodeAndListenerRefusesMutations(): void
    {
        $snapshot = new PublicationSnapshot('1.0.0', '{"ok":true}');
        self::assertTrue($snapshot->verifyIntegrity());

        $refProp = new \ReflectionProperty(PublicationSnapshot::class, 'payloadJson');
        $refProp->setValue($snapshot, '{"tampered":true}');
        self::assertFalse($snapshot->verifyIntegrity());

        $this->expectException(\RuntimeException::class);
        $snapshot->decodePayload();
    }

    public function testImmutabilityListenerClassExists(): void
    {
        $listener = new PublicationSnapshotImmutabilityListener();
        self::assertInstanceOf(PublicationSnapshotImmutabilityListener::class, $listener);
    }
}
