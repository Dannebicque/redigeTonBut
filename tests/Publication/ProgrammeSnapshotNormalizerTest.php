<?php

declare(strict_types=1);

namespace App\Tests\Publication;

use App\Entity\Annee;
use App\Entity\ApcApprentissageCritique;
use App\Entity\ApcCompetence;
use App\Entity\ApcCompetenceSemestre;
use App\Entity\ApcComposanteEssentielle;
use App\Entity\ApcNiveau;
use App\Entity\ApcParcours;
use App\Entity\ApcParcoursNiveau;
use App\Entity\ApcRessource;
use App\Entity\ApcRessourceApprentissageCritique;
use App\Entity\ApcRessourceCompetence;
use App\Entity\ApcSae;
use App\Entity\ApcSaeApprentissageCritique;
use App\Entity\ApcSaeCompetence;
use App\Entity\ApcSaeRessource;
use App\Entity\ApcSituationProfessionnelle;
use App\Entity\Departement;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Publication\Dto\PublishedProgrammeDto;
use App\Publication\Normalizer\ProgrammeSnapshotNormalizer;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Normalizer\StableIdentifierFactory;
use App\Publication\Service\TransitionPolicyResolver;
use App\Publication\Validator\JsonSchemaValidator;
use PHPUnit\Framework\TestCase;

final class ProgrammeSnapshotNormalizerTest extends TestCase
{
    public function testExcludesPrivateDataAndLocalAdaptationAndValidatesAgainstSchema(): void
    {
        $version = $this->buildSampleVersion(Departement::TYPE2, 'MMI', 2027);

        $normalizer = new ProgrammeSnapshotNormalizer(
            new SpecialiteSlugResolver(),
            new StableIdentifierFactory()
        );
        $dto = $normalizer->normalize($version);

        $transition = (new TransitionPolicyResolver())->resolveForVersion(2027);
        $publicPayload = $dto->toPublicProgrammeArray('https://programmes.iut.fr', [
            'revision' => 1,
            'statut' => 'generated',
            'generated_at' => '2026-11-29T12:00:00+00:00',
            'validated_at' => null,
            'published_at' => null,
            'premiere_rentree' => $transition['first_academic_year'],
            'derniere_rentree' => $transition['last_academic_year'],
            'regles_transitoires' => $transition['regles_transitoires'],
            'reference_reglementaire' => null,
            'source_officielle_url' => null,
        ]);

        $json = PublishedProgrammeDto::encodeJson($publicPayload, true);

        // Aucune fuite des données privées / adaptation locale
        self::assertStringNotContainsString('SECRET_COMMENTAIRE_PRIVE', $json);
        self::assertStringNotContainsString('R1.99', $json);
        self::assertStringNotContainsString('SAE 1.99', $json);
        self::assertStringNotContainsString('Ressource locale secrète', $json);
        self::assertStringNotContainsString('SAE locale secrète', $json);

        // Vérification présence données publiques attendues
        self::assertCount(1, $dto->ressources);
        self::assertSame('R1.01', $dto->ressources[0]['code']);
        self::assertSame(['anglais', 'expression'], $dto->ressources[0]['mots_cles']);
        self::assertSame([], $dto->ressources[0]['prerequis_ressources_ids']);
        self::assertCount(1, $dto->saes);
        self::assertSame('SAÉ 1.01', $dto->saes[0]['code']);
        self::assertCount(1, $dto->semestres[0]['ressources_ids']);
        self::assertCount(1, $dto->semestres[0]['saes_ids']);

        // Validation JSON Schema stricte
        $validator = new JsonSchemaValidator(dirname(__DIR__, 2) . '/config/publication/schemas');
        $errors = $validator->validateJsonString($json, 'programme.schema.json');
        self::assertSame([], $errors);
    }

    public function testType3DisambiguatesSemestresAndResourcesByParcours(): void
    {
        $version = $this->buildSampleVersion(Departement::TYPE3, 'Info-Com', 2027);

        $normalizer = new ProgrammeSnapshotNormalizer(
            new SpecialiteSlugResolver(),
            new StableIdentifierFactory()
        );
        $dto = $normalizer->normalize($version);

        self::assertSame('info-com', $dto->specialite['slug']);
        self::assertSame(['infocom'], $dto->specialite['aliases']);
        self::assertCount(2, $dto->semestres);
        self::assertNotSame($dto->semestres[0]['id'], $dto->semestres[1]['id']);
        self::assertNotSame($dto->semestres[0]['slug'], $dto->semestres[1]['slug']);
        self::assertCount(2, $dto->ressources);
        self::assertNotSame($dto->ressources[0]['id'], $dto->ressources[1]['id']);
        self::assertNotSame($dto->ressources[0]['slug'], $dto->ressources[1]['slug']);
    }

    private function buildSampleVersion(string $typeStructure, string $sigle, int $anneeVersion): Version
    {
        $dept = (new Departement())
            ->setSigle($sigle)
            ->setNumeroAnnexe(19)
            ->setTypeDepartement(Departement::SECONDAIRE)
            ->setTypeStructure($typeStructure);
        $dept->setLibelle('Spécialité ' . $sigle);

        $version = (new Version($dept))
            ->setAnnee($anneeVersion)
            ->setLibelle('Programme ' . $anneeVersion)
            ->setEtatPublication('valide')
            ->setTextePresentation('Présentation officielle du BUT.')
            ->setAltBut1(0.0)
            ->setAltBut2(100.0)
            ->setAltBut3(200.0);

        $p1 = (new ApcParcours($version))
            ->setCode('DEV')
            ->setLibelle('Développement web')
            ->setOrdre(1)
            ->setNumeroIdentifiant(1)
            ->setCouleur('#1f4e78')
            ->setDispense(true);
        $version->addApcParcour($p1);

        $p2 = (new ApcParcours($version))
            ->setCode('CREA')
            ->setLibelle('Création numérique')
            ->setOrdre(2)
            ->setNumeroIdentifiant(2)
            ->setCouleur('#aa2233')
            ->setDispense(true);
        $version->addApcParcour($p2);

        $annee1 = (new Annee());
        $annee1->setOrdre(1);
        $annee1->setLibelle('BUT1');
        $annee1->setLibelleLong('LP-BUT 1');
        $version->addAnnee($annee1);

        $comp = (new ApcCompetence($version))
            ->setNumero(1)
            ->setNumeroIdentifiant(1)
            ->setNomCourt('Comprendre')
            ->setLibelle('Comprendre les écosystèmes')
            ->setCouleur('c1');
        $version->addApcCompetence($comp);

        $ce = (new ApcComposanteEssentielle($comp))
            ->setCode('CE1.01')
            ->setOrdre(1)
            ->setLibelle('Analyser avec rigueur');
        $comp->addApcComposanteEssentielle($ce);

        $sp = (new ApcSituationProfessionnelle())->setLibelle('Audit de communication');
        $comp->addApcSituationProfessionnelle($sp);

        $niveau = (new ApcNiveau($comp))
            ->setOrdre(1)
            ->setAnnee($annee1)
            ->setLibelle('Analyser les besoins');
        $comp->addApcNiveau($niveau);

        $pn = new ApcParcoursNiveau();
        $pn->setNiveau($niveau);
        $pn->setParcours($p1);
        $niveau->addApcParcoursNiveau($pn);

        $ac = (new ApcApprentissageCritique($niveau))
            ->setCode('AC11.01')
            ->setOrdre(1)
            ->setLibelle('Présenter une organisation');
        $niveau->addApcApprentissageCritique($ac);

        if ($typeStructure === Departement::TYPE3) {
            $s1a = $this->makeSemestre($annee1, $comp, $p1, 'S1', 1, 1);
            $s1b = $this->makeSemestre($annee1, $comp, $p2, 'S1', 1, 1);

            $r1a = $this->makeRessource($s1a, 'R1.01', 'Anglais DEV', 1, false, $comp, $ac);
            $r1b = $this->makeRessource($s1b, 'R1.01', 'Anglais CREA', 1, false, $comp, $ac);
            $s1a->addApcRessource($r1a);
            $s1b->addApcRessource($r1b);
        } else {
            $s1 = $this->makeSemestre($annee1, $comp, null, 'S1', 1, 1);
            $rPublic = $this->makeRessource($s1, 'R1.01', 'Anglais', 1, false, $comp, $ac);
            $rLocal = $this->makeRessource($s1, 'R1.99', 'Ressource locale secrète', 2, true, $comp, $ac);
            $rPublic->addRessourcesPreRequise($rLocal);

            $saePublic = $this->makeSae($s1, 'SAÉ 1.01', 'Auditer une communication', 1, false, $comp, $ac);
            $saeLocal = $this->makeSae($s1, 'SAE 1.99', 'SAE locale secrète', 2, true, $comp, $ac);

            $sr = new ApcSaeRessource($saePublic, $rPublic);
            $saePublic->addApcSaeRessource($sr);
            $rPublic->getApcSaeRessources()->add($sr);

            $srLocal = new ApcSaeRessource($saeLocal, $rPublic);
            $rPublic->getApcSaeRessources()->add($srLocal);

            $s1->addApcRessource($rPublic);
            $s1->addApcRessource($rLocal);
            $s1->addApcSae($saePublic);
            $s1->addApcSae($saeLocal);
        }

        return $version;
    }

    private function makeSemestre(
        Annee $annee,
        ApcCompetence $comp,
        ?ApcParcours $parcours,
        string $libelle,
        int $ordreLmd,
        int $ordreAnnee,
    ): Semestre {
        $s = new Semestre();
        $s->setLibelle($libelle);
        $s->setOrdreLmd($ordreLmd);
        $s->setOrdreAnnee($ordreAnnee);
        $s->setApcParcours($parcours);
        $s->setNbHeuresRessourceSae(390);
        $s->setNbHeuresProjet(90);
        $s->setPourcentageAdaptationLocale(33);
        $s->setNbHeuresEnseignementLocale(129);
        $annee->addSemestre($s);

        $cs = (new ApcCompetenceSemestre())
            ->setCompetence($comp)
            ->setSemestre($s)
            ->setECTS(6.0);
        $s->addApcCompetenceSemestre($cs);

        return $s;
    }

    private function makeRessource(
        Semestre $semestre,
        string $code,
        string $libelle,
        int $ordre,
        bool $adaptationLocale,
        ApcCompetence $comp,
        ApcApprentissageCritique $ac,
    ): ApcRessource {
        $r = new ApcRessource();
        $r->setSemestre($semestre);
        $r->setCodeMatiere($code);
        $r->setLibelle($libelle);
        $r->setLibelleCourt($libelle);
        $r->setOrdre($ordre);
        $r->setficheAdaptationLocale($adaptationLocale);
        $r->setDescription('Description pédagogique publique.');
        $r->setCommentaire('SECRET_COMMENTAIRE_PRIVE');
        $r->setMotsCles('anglais, expression.');
        $r->setHeuresTotales(20);
        $r->setTdPpn(10);
        $r->setTpPpn(10);
        $r->setIsRessourceLve(true);

        $rc = (new ApcRessourceCompetence($r, $comp))->setCoefficient(1.5);
        $r->addApcRessourceCompetence($rc);

        $rac = new ApcRessourceApprentissageCritique($r, $ac);
        $r->addApcRessourceApprentissageCritique($rac);

        return $r;
    }

    private function makeSae(
        Semestre $semestre,
        string $code,
        string $libelle,
        int $ordre,
        bool $adaptationLocale,
        ApcCompetence $comp,
        ApcApprentissageCritique $ac,
    ): ApcSae {
        $s = new ApcSae();
        $s->setSemestre($semestre);
        $s->setCodeMatiere($code);
        $s->setLibelle($libelle);
        $s->setLibelleCourt($libelle);
        $s->setOrdre($ordre);
        $s->setFicheAdaptationLocale($adaptationLocale);
        $s->setDescription('Description SAÉ publique.');
        $s->setObjectifs('Objectifs pédagogiques.');
        $s->setExemples('Exemples concrets.');
        $s->setCommentaire('SECRET_COMMENTAIRE_PRIVE');
        $s->setProjetPpn(20);

        $sc = (new ApcSaeCompetence($s, $comp))->setCoefficient(2.5);
        $s->addApcSaeCompetence($sc);

        $sac = new ApcSaeApprentissageCritique($s, $ac);
        $s->addApcSaeApprentissageCritique($sac);

        return $s;
    }
}
