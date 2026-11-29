<?php

declare(strict_types=1);

namespace App\Tests\Pdf;

use App\Classes\Apc\TableauCroise;
use App\Classes\Tableau\Structure;
use App\Classes\Tableau\VolumesHoraires;
use App\Entity\Annee;
use App\Entity\ApcParcours;
use App\Entity\Departement;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Pdf\Builder\TableauxSynthesePdfPayloadBuilder;
use App\Pdf\PdfSourceType;
use App\Repository\ApcParcoursRepository;
use App\Repository\SemestreRepository;
use App\Repository\VersionRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Twig\Environment;

final class TableauxSynthesePdfPayloadBuilderTest extends TestCase
{
    /** @var MockObject&VersionRepository */
    private $versionRepository;
    /** @var MockObject&SemestreRepository */
    private $semestreRepository;
    /** @var MockObject&ApcParcoursRepository */
    private $parcoursRepository;
    /** @var MockObject&Structure */
    private $structure;
    /** @var MockObject&TableauCroise */
    private $tableauCroise;
    /** @var MockObject&VolumesHoraires */
    private $volumesHoraires;
    /** @var MockObject&Environment */
    private $twig;
    private TableauxSynthesePdfPayloadBuilder $builder;

    protected function setUp(): void
    {
        $this->versionRepository = $this->createMock(VersionRepository::class);
        $this->semestreRepository = $this->createMock(SemestreRepository::class);
        $this->parcoursRepository = $this->createMock(ApcParcoursRepository::class);
        $this->structure = $this->createMock(Structure::class);
        $this->tableauCroise = $this->createMock(TableauCroise::class);
        $this->volumesHoraires = $this->createMock(VolumesHoraires::class);
        $this->twig = $this->createMock(Environment::class);

        $this->builder = new TableauxSynthesePdfPayloadBuilder(
            $this->versionRepository,
            $this->semestreRepository,
            $this->parcoursRepository,
            $this->structure,
            $this->tableauCroise,
            $this->volumesHoraires,
            $this->twig,
        );
    }

    public function testSupports(): void
    {
        $this->assertTrue($this->builder->supports(PdfSourceType::REFERENTIEL, 'tableau_structure'));
        $this->assertTrue($this->builder->supports(PdfSourceType::REFERENTIEL, 'tableau_croise'));
        $this->assertTrue($this->builder->supports(PdfSourceType::REFERENTIEL, 'tableaux_synthese'));
        $this->assertTrue($this->builder->supports(PdfSourceType::REFERENTIEL, 'tableau-structure'));
        $this->assertTrue($this->builder->supports(PdfSourceType::REFERENTIEL, 'tableau-croise'));
        $this->assertFalse($this->builder->supports(PdfSourceType::REFERENTIEL, 'fiche'));
        $this->assertFalse($this->builder->supports(PdfSourceType::RESSOURCE, 'tableau_structure'));
    }

    public function testBuildTableauStructure(): void
    {
        $version = $this->createMock(Version::class);
        $departement = $this->createMock(Departement::class);
        $version->method('getDepartement')->willReturn($departement);
        $version->method('getSemestres')->willReturn([]);

        $this->versionRepository->expects($this->once())
            ->method('find')
            ->with('12')
            ->willReturn($version);

        $this->structure->expects($this->once())
            ->method('setSemestres')
            ->willReturnSelf();
        $this->structure->expects($this->once())
            ->method('setVersion')
            ->willReturnSelf();
        $this->structure->expects($this->once())
            ->method('getDataJson')
            ->willReturn(['version' => ['total' => 100]]);

        $this->twig->expects($this->once())
            ->method('render')
            ->with('pdf/tableau-structure.html.twig', $this->isType('array'))
            ->willReturn('<html>Tableau Structure</html>');

        $request = $this->builder->build('12', 'tableau_structure', []);

        $this->assertSame('html', $request->type);
        $this->assertSame('tableau-structure.pdf', $request->filename);
        $this->assertSame('<html>Tableau Structure</html>', $request->payload['html']);
        $this->assertNotEmpty($request->sourceHash);
    }

    public function testBuildTableauCroise(): void
    {
        $version = $this->createMock(Version::class);
        $departement = $this->createMock(Departement::class);
        $departement->method('getNumeroAnnexe')->willReturn(15);
        $version->method('getDepartement')->willReturn($departement);

        $semestre = $this->createMock(Semestre::class);
        $semestre->method('getId')->willReturn(101);
        $semestre->method('getOrdreLmd')->willReturn(1);
        $annee = $this->createMock(Annee::class);
        $annee->method('getId')->willReturn(5);
        $semestre->method('getAnnee')->willReturn($annee);

        $this->versionRepository->expects($this->once())
            ->method('find')
            ->with('12')
            ->willReturn($version);

        $this->semestreRepository->expects($this->once())
            ->method('find')
            ->with(101)
            ->willReturn($semestre);

        $this->semestreRepository->expects($this->once())
            ->method('findBy')
            ->with(['annee' => 5])
            ->willReturn([$semestre]);

        $this->tableauCroise->expects($this->once())
            ->method('getDatas')
            ->with($semestre);
        $this->tableauCroise->method('getRessources')->willReturn([]);
        $this->tableauCroise->method('getSaes')->willReturn([]);
        $this->tableauCroise->method('getNiveaux')->willReturn([]);
        $this->tableauCroise->method('getTab')->willReturn([]);
        $this->tableauCroise->method('getCoefficients')->willReturn([]);

        $this->volumesHoraires->expects($this->once())
            ->method('setSemestres')
            ->with([$semestre])
            ->willReturnSelf();
        $this->volumesHoraires->expects($this->once())
            ->method('getDataJson')
            ->willReturn([1 => ['totalEnseignementRessources' => 50]]);

        $this->twig->expects($this->once())
            ->method('render')
            ->with('pdf/tableau-croise.html.twig', $this->isType('array'))
            ->willReturn('<html>Tableau Croise</html>');

        $request = $this->builder->build('12', 'tableau_croise', ['semestreId' => 101]);

        $this->assertSame('html', $request->type);
        $this->assertSame('tableau-croise-101.pdf', $request->filename);
        $this->assertSame('<html>Tableau Croise</html>', $request->payload['html']);
        $this->assertNotEmpty($request->sourceHash);
    }

    public function testBuildSyntheseWithCroiseType(): void
    {
        $version = $this->createMock(Version::class);
        $departement = $this->createMock(Departement::class);
        $departement->method('getNumeroAnnexe')->willReturn(15);
        $version->method('getDepartement')->willReturn($departement);

        $semestre = $this->createMock(Semestre::class);
        $semestre->method('getId')->willReturn(102);
        $semestre->method('getOrdreLmd')->willReturn(2);
        $annee = $this->createMock(Annee::class);
        $annee->method('getId')->willReturn(5);
        $semestre->method('getAnnee')->willReturn($annee);

        $this->versionRepository->expects($this->once())
            ->method('find')
            ->with('12')
            ->willReturn($version);

        $this->semestreRepository->expects($this->once())
            ->method('find')
            ->with(102)
            ->willReturn($semestre);

        $this->semestreRepository->expects($this->once())
            ->method('findBy')
            ->with(['annee' => 5])
            ->willReturn([$semestre]);

        $this->tableauCroise->expects($this->once())
            ->method('getDatas')
            ->with($semestre);
        $this->tableauCroise->method('getRessources')->willReturn([]);
        $this->tableauCroise->method('getSaes')->willReturn([]);
        $this->tableauCroise->method('getNiveaux')->willReturn([]);
        $this->tableauCroise->method('getTab')->willReturn([]);
        $this->tableauCroise->method('getCoefficients')->willReturn([]);

        $this->volumesHoraires->expects($this->once())
            ->method('setSemestres')
            ->with([$semestre])
            ->willReturnSelf();
        $this->volumesHoraires->expects($this->once())
            ->method('getDataJson')
            ->willReturn([2 => ['totalEnseignementRessources' => 40]]);

        $this->twig->expects($this->once())
            ->method('render')
            ->with('pdf/tableau-croise.html.twig', $this->isType('array'))
            ->willReturn('<html>Tableau Croise Synthese</html>');

        $request = $this->builder->build('12', 'tableaux_synthese', ['type' => 'croise', 'semestreId' => 102]);

        $this->assertSame('html', $request->type);
        $this->assertSame('tableau-croise-102.pdf', $request->filename);
    }

    public function testBuildVersionNotFoundThrowsException(): void
    {
        $this->versionRepository->expects($this->once())
            ->method('find')
            ->with('999')
            ->willReturn(null);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Version de référentiel introuvable.');

        $this->builder->build('999', 'tableau_structure');
    }

    public function testBuildTableauCroiseMissingSemestreIdThrowsException(): void
    {
        $version = $this->createMock(Version::class);
        $this->versionRepository->expects($this->once())
            ->method('find')
            ->with('12')
            ->willReturn($version);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Identifiant du semestre manquant pour le tableau croisé.');

        $this->builder->build('12', 'tableau_croise');
    }
}
