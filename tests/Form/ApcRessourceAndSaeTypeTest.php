<?php

declare(strict_types=1);

namespace App\Tests\Form;

use App\Entity\Annee;
use App\Entity\ApcParcours;
use App\Entity\ApcRessource;
use App\Entity\ApcSae;
use App\Entity\BaseEntity;
use App\Entity\Departement;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Form\ApcRessourceType;
use App\Form\ApcSaeType;
use App\Repository\SemestreRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bridge\Doctrine\Form\DoctrineOrmExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\Validator\Validation;

final class ApcRessourceAndSaeTypeTest extends TypeTestCase
{
    private SemestreRepository $semestreRepository;
    /** @var array<int, Semestre> */
    private array $availableSemestres = [];

    protected function setUp(): void
    {
        $this->semestreRepository = $this->createMock(SemestreRepository::class);
        parent::setUp();
    }

    private EntityManagerInterface $em;

    protected function getExtensions(): array
    {
        $metadata = new ClassMetadata(Semestre::class);
        $metadata->identifier = ['id'];
        $metadata->fieldMappings['id'] = [
            'fieldName' => 'id',
            'columnName' => 'id',
            'type' => 'integer',
            'id' => true,
        ];
        $metadata->reflFields['id'] = new \ReflectionProperty(BaseEntity::class, 'id');

        $connection = $this->createMock(\Doctrine\DBAL\Connection::class);
        $connection->method('getConfiguration')->willReturn(new \Doctrine\DBAL\Configuration());

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getClassMetadata')->with(Semestre::class)->willReturn($metadata);
        $em->method('getRepository')->with(Semestre::class)->willReturn($this->semestreRepository);
        $em->method('contains')->willReturn(true);
        $em->method('getConnection')->willReturn($connection);
        $this->em = $em;

        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(Semestre::class)->willReturn($em);

        return [
            new DoctrineOrmExtension($registry),
            new ValidatorExtension(Validation::createValidator()),
        ];
    }

    private function setEntityId(object $entity, int $id): void
    {
        $prop = new \ReflectionProperty(BaseEntity::class, 'id');
        $prop->setValue($entity, $id);
    }

    private function configureSemestreChoices(array $semestres): void
    {
        $this->availableSemestres = $semestres;
        $requestedIds = null;

        $queryBuilder = $this->createMock(QueryBuilder::class);
        $query = $this->getMockBuilder(\Doctrine\ORM\AbstractQuery::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['execute', 'getResult', 'getSQL', '_doExecute', 'setParameter'])
            ->getMockForAbstractClass();
        $query->method('setParameter')->willReturnSelf();
        $query->method('execute')->willReturnCallback(function () use (&$requestedIds): array {
            if ($requestedIds === null) {
                return $this->availableSemestres;
            }

            return array_values(array_filter(
                $this->availableSemestres,
                static fn (Semestre $s): bool => in_array((string) $s->getId(), array_map('strval', $requestedIds), true)
            ));
        });
        $query->method('getResult')->willReturnCallback(fn () => $this->availableSemestres);
        $queryBuilder->method('getQuery')->willReturn($query);
        $queryBuilder->method('getRootAliases')->willReturn(['s']);
        $queryBuilder->method('getRootEntities')->willReturn([Semestre::class]);
        $queryBuilder->method('getEntityManager')->willReturn($this->em);
        $queryBuilder->method('getParameters')->willReturn(new ArrayCollection());
        $queryBuilder->method('expr')->willReturn(new \Doctrine\ORM\Query\Expr());
        $queryBuilder->method('andWhere')->willReturnSelf();
        $queryBuilder->method('setParameter')->willReturnCallback(function ($key, $value) use (&$requestedIds, $queryBuilder) {
            if (is_array($value)) {
                $requestedIds = $value;
            }

            return $queryBuilder;
        });

        $this->semestreRepository->method('findByVersionParcoursBuilder')->willReturn($queryBuilder);
        $this->semestreRepository->method('findBy')->willReturnCallback(fn () => $this->availableSemestres);
    }

    public function testEditType3RessourceWithoutParcoursDoesNotCrash(): void
    {
        $departement = new Departement();
        $departement->setTypeStructure(Departement::TYPE3);

        $version = new Version($departement);
        $annee = new Annee();
        $annee->setOrdre(3);
        $annee->setLibelle('BUT 3');
        $annee->setVersion($version);

        $parcoursA = new ApcParcours($version);
        $parcoursA->setLibelle('Parcours A');
        $this->setEntityId($parcoursA, 1);

        $s5 = new Semestre();
        $s5->setLibelle('S5');
        $s5->setOrdreLmd(5);
        $s5->setAnnee($annee);
        $s5->setApcParcours($parcoursA);
        $this->setEntityId($s5, 50);

        $s6 = new Semestre();
        $s6->setLibelle('S6');
        $s6->setOrdreLmd(6);
        $s6->setAnnee($annee);
        $s6->setApcParcours($parcoursA);
        $this->setEntityId($s6, 60);

        $this->configureSemestreChoices([$s5, $s6]);

        $ressource = new ApcRessource();
        $ressource->setSemestre($s5);
        $ressource->setLibelle('Ressource sans parcours');

        $form = $this->factory->create(ApcRessourceType::class, $ressource, [
            'version' => $version,
            'editable' => true,
            'verouille_croise' => false,
            'parcours' => null,
            'ordre' => 5,
        ]);

        self::assertSame($s5, $form->get('semestre')->getData());

        $choices = array_values($form->get('semestre')->createView()->vars['choices']);
        self::assertCount(2, $choices);
        self::assertSame('S5 | BUT 3 (Parcours A)', $choices[0]->label);

        $form->submit([
            'codeMatiere' => 'R5.01',
            'libelle' => 'Ressource modifiée',
            'ordre' => 2,
            'heuresTotales' => '20',
            'tpPpn' => '10',
            'semestre' => '60',
            'ficheAdaptationLocale' => '0',
            'isRessourceIA' => '0',
            'isRessourceExpression' => '0',
            'isRessourceLve' => '0',
            'isRessourceTEDS' => '0',
            'isRessourcePpp' => '0',
        ]);
        self::assertTrue($form->isSynchronized());
        self::assertSame($s6, $ressource->getSemestre());
        self::assertSame('Ressource modifiée', $ressource->getLibelle());
    }

    public function testEditType3RessourceWithParcoursSelectsMatchingOrdreLmd(): void
    {
        $departement = new Departement();
        $departement->setTypeStructure(Departement::TYPE3);

        $version = new Version($departement);
        $annee = new Annee();
        $annee->setOrdre(3);
        $annee->setLibelle('BUT 3');
        $annee->setVersion($version);

        $parcoursA = new ApcParcours($version);
        $parcoursA->setLibelle('Parcours A');
        $this->setEntityId($parcoursA, 1);

        $parcoursB = new ApcParcours($version);
        $parcoursB->setLibelle('Parcours B');
        $this->setEntityId($parcoursB, 2);

        $s5A = new Semestre();
        $s5A->setLibelle('S5');
        $s5A->setOrdreLmd(5);
        $s5A->setAnnee($annee);
        $parcoursA->addSemestre($s5A);
        $this->setEntityId($s5A, 50);

        $s6B = new Semestre();
        $s6B->setLibelle('S6');
        $s6B->setOrdreLmd(6);
        $s6B->setAnnee($annee);
        $parcoursB->addSemestre($s6B);
        $this->setEntityId($s6B, 61);

        $s5B = new Semestre();
        $s5B->setLibelle('S5');
        $s5B->setOrdreLmd(5);
        $s5B->setAnnee($annee);
        $parcoursB->addSemestre($s5B);
        $this->setEntityId($s5B, 51);

        $this->configureSemestreChoices([$s5B, $s6B]);

        $ressource = new ApcRessource();
        $ressource->setSemestre($s5A);

        $form = $this->factory->create(ApcRessourceType::class, $ressource, [
            'version' => $version,
            'editable' => true,
            'verouille_croise' => false,
            'parcours' => $parcoursB,
            'ordre' => 5,
        ]);

        self::assertSame($s5B, $form->get('semestre')->getData());
    }

    public function testEditType3SaeWithoutParcoursDoesNotCrash(): void
    {
        $departement = new Departement();
        $departement->setTypeStructure(Departement::TYPE3);

        $version = new Version($departement);
        $annee = new Annee();
        $annee->setOrdre(3);
        $annee->setLibelle('BUT 3');
        $annee->setVersion($version);

        $parcoursA = new ApcParcours($version);
        $parcoursA->setLibelle('Parcours A');
        $this->setEntityId($parcoursA, 1);

        $s5 = new Semestre();
        $s5->setLibelle('S5');
        $s5->setOrdreLmd(5);
        $s5->setAnnee($annee);
        $s5->setApcParcours($parcoursA);
        $this->setEntityId($s5, 50);

        $this->configureSemestreChoices([$s5]);

        $sae = new ApcSae();
        $sae->setSemestre($s5);

        $form = $this->factory->create(ApcSaeType::class, $sae, [
            'version' => $version,
            'editable' => true,
            'verouille_croise' => false,
            'parcours' => null,
            'ordre' => 5,
        ]);

        self::assertSame($s5, $form->get('semestre')->getData());
    }
}
