<?php

declare(strict_types=1);

namespace App\Repository\Publication;

use App\Entity\Publication\PublicationEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PublicationEvent>
 */
class PublicationEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PublicationEvent::class);
    }
}
