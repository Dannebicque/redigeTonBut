<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Annee;
use App\Entity\ApcParcours;
use App\Entity\ApcRessource;
use App\Entity\ApcRessourceParcours;
use App\Entity\Semestre;
use PHPUnit\Framework\TestCase;

final class ApcRessourcePrerequisTest extends TestCase
{
    private function createSemestre(int $ordreLmd, int $ordreAnnee, Annee $annee, ?ApcParcours $parcours = null): Semestre
    {
        $semestre = new Semestre();
        $semestre->setOrdreLmd($ordreLmd);
        $semestre->setOrdreAnnee($ordreAnnee);
        $semestre->setAnnee($annee);
        $semestre->setApcParcours($parcours);

        return $semestre;
    }

    private function createAnnee(int $ordre): Annee
    {
        $annee = new Annee();
        $annee->setOrdre($ordre);
        $annee->setLibelle('BUT' . $ordre);

        return $annee;
    }

    public function testCanAcceptPrerequisFromSemestreRules(): void
    {
        $but1 = $this->createAnnee(1);
        $but2 = $this->createAnnee(2);
        $but3 = $this->createAnnee(3);

        $s1 = $this->createSemestre(1, 1, $but1);
        $s2 = $this->createSemestre(2, 1, $but1);
        $s3 = $this->createSemestre(3, 2, $but2);
        $s4 = $this->createSemestre(4, 2, $but2);
        $s5 = $this->createSemestre(5, 3, $but3);
        $s6 = $this->createSemestre(6, 3, $but3);

        // S1 : n'accepte que S1
        self::assertTrue($s1->canAcceptPrerequisFromSemestre($s1));
        self::assertFalse($s1->canAcceptPrerequisFromSemestre($s2));
        self::assertFalse($s1->canAcceptPrerequisFromSemestre($s3));
        self::assertFalse($s1->canAcceptPrerequisFromSemestre(null));

        // S2 : accepte S2 et S1 (N-1 dans la même année)
        self::assertTrue($s2->canAcceptPrerequisFromSemestre($s2));
        self::assertTrue($s2->canAcceptPrerequisFromSemestre($s1));
        self::assertFalse($s2->canAcceptPrerequisFromSemestre($s3));
        self::assertFalse($s2->canAcceptPrerequisFromSemestre($s4));

        // S3 : n'accepte que S3 car S2 est dans BUT 1 (année différente)
        self::assertTrue($s3->canAcceptPrerequisFromSemestre($s3));
        self::assertFalse($s3->canAcceptPrerequisFromSemestre($s2));
        self::assertFalse($s3->canAcceptPrerequisFromSemestre($s1));
        self::assertFalse($s3->canAcceptPrerequisFromSemestre($s4));

        // S4 : accepte S4 et S3 (N-1 dans la même année BUT 2)
        self::assertTrue($s4->canAcceptPrerequisFromSemestre($s4));
        self::assertTrue($s4->canAcceptPrerequisFromSemestre($s3));
        self::assertFalse($s4->canAcceptPrerequisFromSemestre($s2));
        self::assertFalse($s4->canAcceptPrerequisFromSemestre($s1));
        self::assertFalse($s4->canAcceptPrerequisFromSemestre($s5));

        // S5 : n'accepte que S5 car S4 est dans BUT 2 (année différente)
        self::assertTrue($s5->canAcceptPrerequisFromSemestre($s5));
        self::assertFalse($s5->canAcceptPrerequisFromSemestre($s4));
        self::assertFalse($s5->canAcceptPrerequisFromSemestre($s3));

        // S6 : accepte S6 et S5 (N-1 dans la même année BUT 3)
        self::assertTrue($s6->canAcceptPrerequisFromSemestre($s6));
        self::assertTrue($s6->canAcceptPrerequisFromSemestre($s5));
        self::assertFalse($s6->canAcceptPrerequisFromSemestre($s4));
        self::assertFalse($s6->canAcceptPrerequisFromSemestre($s1));
    }

    public function testCanAcceptPrerequisFromSemestreWithParcours(): void
    {
        $but1 = $this->createAnnee(1);
        $parcoursA = new ApcParcours();
        $parcoursB = new ApcParcours();

        $s1A = $this->createSemestre(1, 1, $but1, $parcoursA);
        $s1B = $this->createSemestre(1, 1, $but1, $parcoursB);
        $s2A = $this->createSemestre(2, 1, $but1, $parcoursA);

        self::assertTrue($s2A->canAcceptPrerequisFromSemestre($s1A));
        self::assertFalse($s2A->canAcceptPrerequisFromSemestre($s1B));
    }

    public function testGetRessourcesPreRequisesOrdreFiltersAndSorts(): void
    {
        $but1 = $this->createAnnee(1);
        $but2 = $this->createAnnee(2);

        $s1 = $this->createSemestre(1, 1, $but1);
        $s2 = $this->createSemestre(2, 1, $but1);
        $s3 = $this->createSemestre(3, 2, $but2);
        $s4 = $this->createSemestre(4, 2, $but2);

        // Ressource dans S4
        $resTarget = new ApcRessource();
        $resTarget->setSemestre($s4);
        $resTarget->setOrdre(5);
        $resTarget->setCodeMatiere('R4.05');

        // Prérequis valides : dans S3 et dans S4
        $preS3B = new ApcRessource();
        $preS3B->setSemestre($s3);
        $preS3B->setOrdre(2);
        $preS3B->setCodeMatiere('R3.02');

        $preS3A = new ApcRessource();
        $preS3A->setSemestre($s3);
        $preS3A->setOrdre(1);
        $preS3A->setCodeMatiere('R3.01');

        $preS4 = new ApcRessource();
        $preS4->setSemestre($s4);
        $preS4->setOrdre(1);
        $preS4->setCodeMatiere('R4.01');

        // Prérequis non autorisés (années antérieures BUT 1)
        $preS1 = new ApcRessource();
        $preS1->setSemestre($s1);
        $preS1->setOrdre(1);
        $preS1->setCodeMatiere('R1.01');

        $preS2 = new ApcRessource();
        $preS2->setSemestre($s2);
        $preS2->setOrdre(1);
        $preS2->setCodeMatiere('R2.01');

        // Ajout des prérequis
        $resTarget->addRessourcesPreRequise($preS1);
        $resTarget->addRessourcesPreRequise($preS2);
        $resTarget->addRessourcesPreRequise($preS3B);
        $resTarget->addRessourcesPreRequise($preS3A);
        $resTarget->addRessourcesPreRequise($preS4);

        $orderedPrerequis = $resTarget->getRessourcesPreRequisesOrdre($s4);

        // Seuls S3 et S4 doivent être conservés, triés par semestre puis ordre
        self::assertCount(3, $orderedPrerequis);
        self::assertSame('R3.01', $orderedPrerequis[0]->getCodeMatiere());
        self::assertSame('R3.02', $orderedPrerequis[1]->getCodeMatiere());
        self::assertSame('R4.01', $orderedPrerequis[2]->getCodeMatiere());
    }

    public function testRessourceCannotHaveItselfAsPrerequis(): void
    {
        $but1 = $this->createAnnee(1);
        $s1 = $this->createSemestre(1, 1, $but1);

        $res = new ApcRessource();
        $res->setSemestre($s1);
        $res->setOrdre(1);
        $res->setCodeMatiere('R1.01');

        $res->addRessourcesPreRequise($res);

        self::assertCount(0, $res->getRessourcesPreRequises());
        self::assertCount(0, $res->getRessourcesPreRequisesOrdre($s1));
    }

    public function testParcoursFilteringOnPrerequis(): void
    {
        $but2 = $this->createAnnee(2);
        $s3 = $this->createSemestre(3, 2, $but2);
        $s4 = $this->createSemestre(4, 2, $but2);

        $parcoursA = new ApcParcours();
        $parcoursB = new ApcParcours();

        // Assign fake reflection IDs
        $refParcA = new \ReflectionProperty(\App\Entity\BaseEntity::class, 'id');
        $refParcA->setAccessible(true);
        $refParcA->setValue($parcoursA, 10);

        $refParcB = new \ReflectionProperty(\App\Entity\BaseEntity::class, 'id');
        $refParcB->setAccessible(true);
        $refParcB->setValue($parcoursB, 20);

        $resTarget = new ApcRessource();
        $resTarget->setSemestre($s4);
        $resTarget->setCodeMatiere('R4.01');

        // Prérequis 1 : commun (pas de parcours restreint)
        $preCommon = new ApcRessource();
        $preCommon->setSemestre($s3);
        $preCommon->setCodeMatiere('R3.01');
        $preCommon->setOrdre(1);

        // Prérequis 2 : parcours A
        $preParcA = new ApcRessource();
        $preParcA->setSemestre($s3);
        $preParcA->setCodeMatiere('R3.02');
        $preParcA->setOrdre(2);
        $linkA = new ApcRessourceParcours($preParcA, $parcoursA);
        $preParcA->addApcRessourceParcour($linkA);

        // Prérequis 3 : parcours B
        $preParcB = new ApcRessource();
        $preParcB->setSemestre($s3);
        $preParcB->setCodeMatiere('R3.03');
        $preParcB->setOrdre(3);
        $linkB = new ApcRessourceParcours($preParcB, $parcoursB);
        $preParcB->addApcRessourceParcour($linkB);

        $resTarget->addRessourcesPreRequise($preCommon);
        $resTarget->addRessourcesPreRequise($preParcA);
        $resTarget->addRessourcesPreRequise($preParcB);

        // Si on demande pour le parcours A, on doit avoir le tronc commun et le prérequis A, pas le B
        $prerequisForA = $resTarget->getRessourcesPreRequisesOrdre($s4, $parcoursA);
        self::assertCount(2, $prerequisForA);
        self::assertSame('R3.01', $prerequisForA[0]->getCodeMatiere());
        self::assertSame('R3.02', $prerequisForA[1]->getCodeMatiere());

        // Si on demande pour le parcours B, on doit avoir le tronc commun et le prérequis B, pas le A
        $prerequisForB = $resTarget->getRessourcesPreRequisesOrdre($s4, $parcoursB);
        self::assertCount(2, $prerequisForB);
        self::assertSame('R3.01', $prerequisForB[0]->getCodeMatiere());
        self::assertSame('R3.03', $prerequisForB[1]->getCodeMatiere());

        // Si aucun parcours n'est spécifié, tous les parcours valides pour les semestres autorisés sont retournés
        $allPrerequis = $resTarget->getRessourcesPreRequisesOrdre($s4, null);
        self::assertCount(3, $allPrerequis);
    }
}
