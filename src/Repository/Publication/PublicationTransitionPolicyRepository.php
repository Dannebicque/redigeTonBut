<?php

declare(strict_types=1);

namespace App\Repository\Publication;

use App\Entity\Publication\PublicationTransitionPolicy;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PublicationTransitionPolicy>
 */
class PublicationTransitionPolicyRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PublicationTransitionPolicy::class);
    }

    /**
     * @return PublicationTransitionPolicy[]
     */
    public function findActiveOrdered(): array
    {
        return $this->createQueryBuilder('p')
            ->andWhere('p.isActive = true')
            ->orderBy('p.academicYear', 'ASC')
            ->addOrderBy('p.butYear', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
