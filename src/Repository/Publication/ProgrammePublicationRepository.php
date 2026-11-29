<?php

declare(strict_types=1);

namespace App\Repository\Publication;

use App\Entity\Departement;
use App\Entity\Publication\ProgrammePublication;
use App\Publication\Enum\PublicationStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Uid\Uuid;

/**
 * @extends ServiceEntityRepository<ProgrammePublication>
 */
class ProgrammePublicationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProgrammePublication::class);
    }

    public function findByUuid(string $id): ?ProgrammePublication
    {
        try {
            $uuid = Uuid::fromString($id);
        } catch (\Throwable) {
            return null;
        }

        return $this->find($uuid);
    }

    public function getNextRevision(Departement $departement, int $versionAnnee): int
    {
        $max = $this->createQueryBuilder('p')
            ->select('MAX(p.revision)')
            ->andWhere('p.departement = :departement')
            ->andWhere('p.versionAnnee = :annee')
            ->setParameter('departement', $departement)
            ->setParameter('annee', $versionAnnee)
            ->getQuery()
            ->getSingleScalarResult();

        return $max !== null ? ((int) $max + 1) : 1;
    }

    public function findLatestRevision(Departement $departement, int $versionAnnee): ?ProgrammePublication
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.departement = :departement')
            ->andWhere('p.versionAnnee = :annee')
            ->setParameter('departement', $departement)
            ->setParameter('annee', $versionAnnee)
            ->orderBy('p.revision', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findCurrentPublished(Departement $departement, int $versionAnnee): ?ProgrammePublication
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.departement = :departement')
            ->andWhere('p.versionAnnee = :annee')
            ->andWhere('p.status = :status')
            ->andWhere('p.isCurrentForVersion = true')
            ->setParameter('departement', $departement)
            ->setParameter('annee', $versionAnnee)
            ->setParameter('status', PublicationStatus::PUBLISHED)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return ProgrammePublication[]
     */
    public function findAllCurrentPublished(): array
    {
        return $this->createQueryBuilder('p')
            ->innerJoin('p.departement', 'd')->addSelect('d')
            ->innerJoin('p.snapshot', 's')->addSelect('s')
            ->andWhere('p.status = :status')
            ->andWhere('p.isCurrentForVersion = true')
            ->setParameter('status', PublicationStatus::PUBLISHED)
            ->orderBy('d.numeroAnnexe', 'ASC')
            ->addOrderBy('p.versionAnnee', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return ProgrammePublication[]
     */
    public function findSupersededRevisions(Departement $departement, int $versionAnnee): array
    {
        return $this->createQueryBuilder('p')
            ->innerJoin('p.snapshot', 's')->addSelect('s')
            ->andWhere('p.departement = :departement')
            ->andWhere('p.versionAnnee = :annee')
            ->andWhere('p.status = :status')
            ->setParameter('departement', $departement)
            ->setParameter('annee', $versionAnnee)
            ->setParameter('status', PublicationStatus::SUPERSEDED)
            ->orderBy('p.revision', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return ProgrammePublication[]
     */
    public function findFiltered(?Departement $departement = null, ?int $versionAnnee = null, ?PublicationStatus $status = null): array
    {
        $qb = $this->createQueryBuilder('p')
            ->innerJoin('p.departement', 'd')->addSelect('d')
            ->orderBy('d.sigle', 'ASC')
            ->addOrderBy('p.versionAnnee', 'DESC')
            ->addOrderBy('p.revision', 'DESC');

        if ($departement !== null) {
            $qb->andWhere('p.departement = :departement')->setParameter('departement', $departement);
        }

        if ($versionAnnee !== null) {
            $qb->andWhere('p.versionAnnee = :annee')->setParameter('annee', $versionAnnee);
        }

        if ($status !== null) {
            $qb->andWhere('p.status = :status')->setParameter('status', $status);
        }

        return $qb->getQuery()->getResult();
    }
}
