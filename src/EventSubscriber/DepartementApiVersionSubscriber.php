<?php

namespace App\EventSubscriber;

use ApiPlatform\Symfony\EventListener\EventPriorities;
use App\Entity\Departement;
use App\Repository\VersionRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ViewEvent;
use Symfony\Component\HttpKernel\KernelEvents;

class DepartementApiVersionSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly VersionRepository $versionRepository)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::VIEW => ['applyVersion', EventPriorities::PRE_SERIALIZE]];
    }

    public function applyVersion(ViewEvent $event): void
    {
        $request = $event->getRequest();
        $annee = $request->query->get('annee');
        if ($annee === null || $annee === '' || !str_starts_with($request->getPathInfo(), '/api/departements')) {
            return;
        }

        $result = $event->getControllerResult();
        $departements = is_iterable($result) ? $result : [$result];
        foreach ($departements as $departement) {
            if ($departement instanceof Departement) {
                $departement->setVersionApi(
                    $this->versionRepository->findOneByAnneeAndDepartement($departement, (int) $annee)
                );
            }
        }
    }
}
