<?php

declare(strict_types=1);

namespace App\Repository\Publication;

use App\Entity\Publication\PublicationSnapshot;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PublicationSnapshot>
 */
class PublicationSnapshotRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PublicationSnapshot::class);
    }
}
