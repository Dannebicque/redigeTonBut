<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Publication\PublicationSnapshot;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

#[AsDoctrineListener(event: Events::onFlush)]
final class PublicationSnapshotImmutabilityListener
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof PublicationSnapshot) {
                throw new \LogicException(sprintf(
                    'Le snapshot immuable %s ne peut pas être modifié après sa création.',
                    (string) $entity->getId(),
                ));
            }
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            if ($entity instanceof PublicationSnapshot) {
                throw new \LogicException(sprintf(
                    'Le snapshot immuable %s ne peut pas être supprimé.',
                    (string) $entity->getId(),
                ));
            }
        }
    }
}
