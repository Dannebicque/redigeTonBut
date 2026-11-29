<?php

namespace App\Controller;

use App\Repository\ApcRessourceRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/preconisations-horaires', name: 'preconisations_horaires_')]
#[IsGranted('ROLE_GT')]
class PreconisationHorairesController extends BaseController
{
    #[Route('/', name: 'index', methods: ['GET', 'POST'])]
    public function index(Request $request, ApcRessourceRepository $apcRessourceRepository): Response
    {
        $version = $this->getVersion();
        if ($version === null) {
            return $this->redirectNoVersion();
        }

        $ressources = $apcRessourceRepository->findByVersion($version);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('preconisations_horaires', (string) $request->request->get('_token'))) {
                $this->addFlashBag('danger', 'Jeton de sécurité invalide.');

                return $this->redirectToRoute('preconisations_horaires_index');
            }

            $values = $request->request->all('preco');
            foreach ($ressources as $ressource) {
                $row = $values[$ressource->getId()] ?? null;
                if (!is_array($row)) {
                    continue;
                }

                $ressource->setCmPreco($this->toFloat($row['cm'] ?? null));
                $ressource->setTdPreco($this->toFloat($row['td'] ?? null));
                $ressource->setTpPreco($this->toFloat($row['tp'] ?? null));
            }

            $this->entityManager->flush();
            $this->addFlashBag('success', 'Les préconisations horaires ont été enregistrées.');

            return $this->redirectToRoute('preconisations_horaires_index');
        }

        $parSemestre = [];
        foreach ($ressources as $ressource) {
            $semestre = $ressource->getSemestre();
            $parSemestre[$semestre->getOrdreLmd()]['semestre'] = $semestre;
            $parSemestre[$semestre->getOrdreLmd()]['ressources'][] = $ressource;
        }
        ksort($parSemestre);

        return $this->render('preconisations_horaires/index.html.twig', [
            'version' => $version,
            'groupes' => $parSemestre,
        ]);
    }

    private function toFloat(mixed $value): float
    {
        $value = str_replace(',', '.', trim((string) $value));

        return is_numeric($value) ? max(0.0, (float) $value) : 0.0;
    }
}
