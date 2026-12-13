<?php

declare(strict_types=1);

namespace App\Tests\Controller\Formation;

use App\Classes\DataUserSession;
use App\Controller\formation\ApcAjaxRessourceController;
use App\Entity\Annee;
use App\Entity\ApcParcours;
use App\Entity\ApcRessource;
use App\Entity\BaseEntity;
use App\Entity\Departement;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Repository\ApcRessourceParcoursRepository;
use App\Repository\ApcRessourceRepository;
use App\Repository\DepartementRepository;
use App\Repository\SemestreRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ApcAjaxRessourceControllerTest extends TestCase
{
    private function setEntityId(object $entity, int $id): void
    {
        $prop = new \ReflectionProperty(BaseEntity::class, 'id');
        $prop->setValue($entity, $id);
    }

    private function createController(Version $version): ApcAjaxRessourceController
    {
        $dataUserSession = $this->createMock(DataUserSession::class);
        $dataUserSession->method('getVersion')->willReturn($version);

        $departementRepository = $this->createMock(DepartementRepository::class);
        $requestStack = new RequestStack();

        $authChecker = $this->createMock(\Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface::class);
        $authChecker->method('isGranted')->willReturn(false);

        $tokenStorage = $this->createMock(\Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface::class);
        $tokenStorage->method('getToken')->willReturn(null);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(static fn (string $id): bool => in_array($id, ['security.authorization_checker', 'security.token_storage'], true));
        $container->method('get')->willReturnMap([
            ['security.authorization_checker', $authChecker],
            ['security.token_storage', $tokenStorage],
        ]);

        $controller = new ApcAjaxRessourceController();
        $controller->setDataUserSession($dataUserSession);
        $controller->setDepartementRepository($departementRepository);
        $controller->setRequestStack($requestStack);
        $controller->setContainer($container);

        return $controller;
    }

    public function testAjaxPrerequisAndAjaxParcoursReturnAllParcoursInType3(): void
    {
        $departement = new Departement();
        $departement->setTypeStructure(Departement::TYPE3);

        $version = new Version($departement);
        $annee = new Annee();
        $annee->setOrdre(3);
        $annee->setLibelle('BUT 3');
        $annee->setVersion($version);
        $version->addAnnee($annee);

        $parcoursA = new ApcParcours($version);
        $parcoursA->setLibelle('Parcours A');
        $parcoursA->setCode('PA');
        $this->setEntityId($parcoursA, 1);
        $version->addApcParcour($parcoursA);

        $parcoursB = new ApcParcours($version);
        $parcoursB->setLibelle('Parcours B');
        $parcoursB->setCode('PB');
        $this->setEntityId($parcoursB, 2);
        $version->addApcParcour($parcoursB);

        $s5 = new Semestre();
        $s5->setLibelle('S5');
        $s5->setOrdreLmd(5);
        $s5->setAnnee($annee);
        $s5->setApcParcours($parcoursA);
        $annee->addSemestre($s5);
        $this->setEntityId($s5, 50);

        $ressource = new ApcRessource();
        $ressource->setSemestre($s5);
        $this->setEntityId($ressource, 100);

        $semestreRepo = $this->createMock(SemestreRepository::class);
        $semestreRepo->method('find')->with(50)->willReturn($s5);

        $apcRessourceParcoursRepo = $this->createMock(ApcRessourceParcoursRepository::class);
        $apcRessourceParcoursRepo->method('findBySemestreEtPrecedent')->willReturn([]);
        $apcRessourceParcoursRepo->method('findArrayIdRessource')->with(100)->willReturn([]);

        $apcRessourceRepo = $this->createMock(ApcRessourceRepository::class);
        $apcRessourceRepo->method('find')->with(100)->willReturn($ressource);

        $controller = $this->createController($version);

        // 1) ajaxPrerequis ne doit plus lever d'erreur "Call to a member function toArray() on array"
        $prerequisReq = Request::create('/formation/api/ressource/ajax-prerequis', 'POST', [], [], [], [], json_encode([
            'semestre' => 50,
            'ressource' => 100,
        ]));
        $prerequisResp = $controller->ajaxPrerequis($semestreRepo, $apcRessourceParcoursRepo, $apcRessourceRepo, $prerequisReq);
        self::assertSame(200, $prerequisResp->getStatusCode());
        self::assertSame('[]', $prerequisResp->getContent());

        // 2) ajaxParcours doit retourner tous les parcours de la version en TYPE3
        $parcoursReq = Request::create('/formation/api/ressource/ajax-parcours', 'POST', [], [], [], [], json_encode([
            'semestre' => 50,
            'ressource' => 100,
        ]));
        $parcoursResp = $controller->ajaxParcours($semestreRepo, $apcRessourceParcoursRepo, $parcoursReq);
        self::assertSame(200, $parcoursResp->getStatusCode());

        $data = json_decode((string) $parcoursResp->getContent(), true);
        self::assertCount(2, $data);
        self::assertSame('Parcours A', $data[0]['libelle']);
        self::assertSame('Parcours B', $data[1]['libelle']);
        self::assertFalse($data[0]['checked']);
        self::assertFalse($data[1]['checked']);
    }
}
