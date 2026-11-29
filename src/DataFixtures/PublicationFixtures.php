<?php

declare(strict_types=1);

namespace App\DataFixtures;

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
use App\Entity\Publication\PublicationTransitionPolicy;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Publication\Service\PublicationWorkflowManager;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;

/**
 * Jeu de données de démonstration/recette pour le module de publication ouverte :
 * - Matrice de transition 2026–2029 (12 lignes)
 * - Spécialités MMI (type2, 2021 & 2027) et Info-Com (type3, 2027) si absentes
 * - Génération + validation des publications pilotes associées
 *
 * Exécution isolée :
 * `php bin/console doctrine:fixtures:load --group=publication --append`
 */
final class PublicationFixtures extends Fixture implements FixtureGroupInterface
{
    public function __construct(
        private readonly PublicationWorkflowManager $workflowManager,
    ) {
    }

    /**
     * @return list<string>
     */
    public static function getGroups(): array
    {
        return ['publication'];
    }

    public function load(ObjectManager $manager): void
    {
        $this->seedTransitionPolicies($manager);

        $mmi2021 = $this->ensureVersion($manager, 'MMI', 'Métiers du Multimédia et de l\'Internet', 23, Departement::TERTIAIRE, Departement::TYPE2, 2021);
        $mmi2027 = $this->ensureVersion($manager, 'MMI', 'Métiers du Multimédia et de l\'Internet', 23, Departement::TERTIAIRE, Departement::TYPE2, 2027);
        $infocom2027 = $this->ensureVersion($manager, 'Info-Com', 'Information-Communication', 18, Departement::TERTIAIRE, Departement::TYPE3, 2027);

        $manager->flush();

        foreach ([$mmi2021, $mmi2027, $infocom2027] as $version) {
            $pub = $this->workflowManager->generate(
                version: $version,
                regulatoryReference: $version->getAnnee() === 2021 ? 'Arrêté du 15 avril 2022 relatif au B.U.T.' : null,
            );
            $this->workflowManager->validate($pub);
        }
    }

    private function seedTransitionPolicies(ObjectManager $manager): void
    {
        $repo = $manager->getRepository(PublicationTransitionPolicy::class);
        $matrix = [
            [2026, 1, 2021, 'Rentrée 2026 — BUT1 PN 2021'],
            [2026, 2, 2021, 'Rentrée 2026 — BUT2 PN 2021'],
            [2026, 3, 2021, 'Rentrée 2026 — BUT3 PN 2021'],
            [2027, 1, 2027, 'Rentrée 2027 — BUT1 PN 2027 (entrée réforme)'],
            [2027, 2, 2021, 'Rentrée 2027 — BUT2 PN 2021 (cohorte 2026)'],
            [2027, 3, 2021, 'Rentrée 2027 — BUT3 PN 2021 (cohorte 2025)'],
            [2028, 1, 2027, 'Rentrée 2028 — BUT1 PN 2027'],
            [2028, 2, 2027, 'Rentrée 2028 — BUT2 PN 2027'],
            [2028, 3, 2021, 'Rentrée 2028 — BUT3 PN 2021 (dernière cohorte 2021)'],
            [2029, 1, 2027, 'Rentrée 2029 — BUT1 PN 2027'],
            [2029, 2, 2027, 'Rentrée 2029 — BUT2 PN 2027'],
            [2029, 3, 2027, 'Rentrée 2029 — BUT3 PN 2027 (extinction 2021 achevée)'],
        ];

        foreach ($matrix as [$academicYear, $butYear, $targetVersion, $label]) {
            $existing = $repo->findOneBy(['academicYear' => $academicYear, 'butYear' => $butYear]);
            if ($existing === null) {
                $manager->persist(new PublicationTransitionPolicy($academicYear, $butYear, $targetVersion, $label, true));
            }
        }
    }

    private function ensureVersion(
        ObjectManager $manager,
        string $sigle,
        string $libelle,
        int $numeroAnnexe,
        string $typeDepartement,
        string $typeStructure,
        int $anneeVersion,
    ): Version {
        $deptRepo = $manager->getRepository(Departement::class);
        $dept = $deptRepo->findOneBy(['sigle' => $sigle]);
        if (!$dept instanceof Departement) {
            $dept = (new Departement())
                ->setSigle($sigle)
                ->setNumeroAnnexe($numeroAnnexe)
                ->setTypeDepartement($typeDepartement)
                ->setTypeStructure($typeStructure);
            $dept->setLibelle($libelle);
            $manager->persist($dept);
        }

        foreach ($dept->getVersions() as $existingVersion) {
            if ($existingVersion->getAnnee() === $anneeVersion) {
                return $existingVersion;
            }
        }

        $version = (new Version($dept))
            ->setAnnee($anneeVersion)
            ->setTextePresentation(sprintf('Programme national %d de la spécialité %s (%s).', $anneeVersion, $sigle, $libelle))
            ->setAltBut1(0.0)
            ->setAltBut2(0.0)
            ->setAltBut3(0.0);
        $version->setLibelle('Programme ' . $anneeVersion);
        $manager->persist($version);

        $parcours = (new ApcParcours($version))
            ->setCode($sigle === 'MMI' ? 'CN' : 'COM')
            ->setLibelle($sigle === 'MMI' ? 'Création numérique' : 'Communication des organisations')
            ->setOrdre(1)
            ->setNumeroIdentifiant(1)
            ->setCouleur('#0b2e59')
            ->setDispense(true);
        $version->addApcParcour($parcours);
        $manager->persist($parcours);

        $annee = new Annee();
        $annee->setOrdre(1);
        $annee->setLibelle('BUT1');
        $annee->setLibelleLong('LP-BUT 1');
        $version->addAnnee($annee);
        $manager->persist($annee);

        $comp = (new ApcCompetence($version))
            ->setNumero(1)
            ->setNumeroIdentifiant(1)
            ->setNomCourt('Concevoir')
            ->setLibelle('Concevoir un dispositif professionnel')
            ->setCouleur('c1');
        $version->addApcCompetence($comp);
        $manager->persist($comp);

        $niveau = (new ApcNiveau($comp))
            ->setOrdre(1)
            ->setAnnee($annee)
            ->setLibelle('Analyser un besoin simple');
        $comp->addApcNiveau($niveau);
        $manager->persist($niveau);

        $ac = (new ApcApprentissageCritique($niveau))
            ->setCode('AC11.01')
            ->setOrdre(1)
            ->setLibelle('Identifier les attentes et contraintes d\'un commanditaire');
        $niveau->addApcApprentissageCritique($ac);
        $manager->persist($ac);

        $sem = new Semestre();
        $sem->setLibelle('S1');
        $sem->setOrdreLmd(1);
        $sem->setOrdreAnnee(1);
        $sem->setNbHeuresRessourceSae(380);
        $sem->setNbHeuresProjet(80);
        $sem->setPourcentageAdaptationLocale(33);
        $sem->setNbHeuresEnseignementLocale(120);
        if ($typeStructure === Departement::TYPE3) {
            $sem->setApcParcours($parcours);
        }
        $annee->addSemestre($sem);
        $manager->persist($sem);

        $compSem = (new ApcCompetenceSemestre())->setCompetence($comp)->setSemestre($sem)->setECTS(6.0);
        $sem->addApcCompetenceSemestre($compSem);
        $manager->persist($compSem);

        $res = new ApcRessource();
        $res->setSemestre($sem);
        $res->setCodeMatiere('R1.01');
        $res->setLibelle('Fondamentaux de la spécialité');
        $res->setLibelleCourt('Fondamentaux');
        $res->setOrdre(1);
        $res->setficheAdaptationLocale(false);
        $res->setDescription('Introduction méthodologique et culturelle.');
        $res->setHeuresTotales(24);
        $res->setTdPpn(12);
        $res->setTpPpn(12);
        $sem->addApcRessource($res);
        $manager->persist($res);

        $resComp = (new ApcRessourceCompetence($res, $comp))->setCoefficient(1.0);
        $res->addApcRessourceCompetence($resComp);
        $manager->persist($resComp);

        $resAc = new ApcRessourceApprentissageCritique($res, $ac);
        $res->addApcRessourceApprentissageCritique($resAc);
        $manager->persist($resAc);

        $sae = new ApcSae();
        $sae->setSemestre($sem);
        $sae->setCodeMatiere('SAÉ 1.01');
        $sae->setLibelle('Diagnostic et première réalisation');
        $sae->setLibelleCourt('Diagnostic');
        $sae->setOrdre(1);
        $sae->setFicheAdaptationLocale(false);
        $sae->setDescription('Mise en situation professionnelle encadrée.');
        $sae->setObjectifs('Mobiliser les apprentissages du semestre 1.');
        $sae->setProjetPpn(20);
        $sem->addApcSae($sae);
        $manager->persist($sae);

        $saeComp = (new ApcSaeCompetence($sae, $comp))->setCoefficient(2.0);
        $sae->addApcSaeCompetence($saeComp);
        $manager->persist($saeComp);

        $saeAc = new ApcSaeApprentissageCritique($sae, $ac);
        $sae->addApcSaeApprentissageCritique($saeAc);
        $manager->persist($saeAc);

        $saeRes = new ApcSaeRessource($sae, $res);
        $sae->addApcSaeRessource($saeRes);
        $res->getApcSaeRessources()->add($saeRes);
        $manager->persist($saeRes);

        return $version;
    }
}
