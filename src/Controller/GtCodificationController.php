<?php

namespace App\Controller;

use App\Entity\ApcParcours;
use App\Entity\ApcRessource;
use App\Entity\ApcSae;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Utils\Codification;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_GT')]
#[Route('/gt/codification', name: 'gt_codification_')]
class GtCodificationController extends BaseController
{
    private const string CSRF = 'gt_codification';

    #[Route('', name: 'index')]
    public function index(CsrfTokenManagerInterface $csrfTokenManager): Response
    {
        $departement = $this->getDepartement();
        if ($departement instanceof RedirectResponse) {
            return $departement;
        }

        $version = $this->getVersion();
        if ($version === null) {
            $this->addFlashBag('danger', 'Aucune version active.');

            return $this->redirectToRoute('gt_index');
        }

        $parcours = $version->getApcParcours()->toArray();

        return $this->render('gt/codification.html.twig', [
            'currentDepartement' => $departement,
            'version' => $version,
            'colonnes' => count($parcours) > 1 ? $parcours : [null],
            'semestres' => $this->construitSemestres($version, $parcours),
            'csrfToken' => $csrfTokenManager->getToken(self::CSRF)->getValue(),
        ]);
    }

    #[Route('/enregistrer', name: 'save', methods: ['POST'])]
    public function save(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            $this->addFlashBag('danger', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('gt_codification_index');
        }

        $version = $this->getVersion();
        if ($version === null) {
            return $this->redirectToRoute('gt_index');
        }

        $saisies = $request->request->all('ordre');
        $nb = 0;
        foreach ($version->getSemestres() as $semestre) {
            foreach ($semestre->getApcRessources() as $ressource) {
                $nb += $this->applique($ressource, $saisies['r'][$ressource->getId()] ?? null);
            }
            foreach ($semestre->getApcSaes() as $sae) {
                $nb += $this->applique($sae, $saisies['s'][$sae->getId()] ?? null);
            }
        }

        $this->entityManager->flush();
        $this->addFlashBag('success', sprintf('%d ordre(s) modifié(s), codes mis à jour.', $nb));

        return $this->redirectToRoute('gt_codification_index');
    }

    #[Route('/figer', name: 'lock', methods: ['POST'])]
    public function lock(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(self::CSRF, (string) $request->request->get('_token'))) {
            $this->addFlashBag('danger', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('gt_codification_index');
        }

        $version = $this->getVersion();
        if ($version instanceof Version) {
            $version->setCodificationFigee(!$version->isCodificationFigee());
            $this->entityManager->flush();
            $this->addFlashBag('success', $version->isCodificationFigee()
                ? 'Codification figée : les commandes ne renumérotent plus cette version.'
                : 'Codification libérée : les commandes peuvent renuméroter cette version.');
        }

        return $this->redirectToRoute('gt_codification_index');
    }

    private function applique(ApcRessource|ApcSae $matiere, mixed $saisie): int
    {
        if ($saisie === null || !ctype_digit((string) $saisie) || (int) $saisie < 1) {
            return 0;
        }

        $ordre = (int) $saisie;
        if ($matiere->getOrdre() === $ordre) {
            return 0;
        }

        $matiere->setOrdre($ordre);
        $matiere instanceof ApcSae
            ? $matiere->setCodeMatiere(Codification::codeSae($matiere, $matiere->getApcSaeParcours()))
            : $matiere->setCodeMatiere(Codification::codeRessource($matiere, $matiere->getApcRessourceParcours()));

        return 1;
    }

    /**
     * @param ApcParcours[] $parcours
     */
    private function construitSemestres(Version $version, array $parcours): array
    {
        $parSemestre = [];
        foreach ($version->getSemestres() as $semestre) {
            $parSemestre[$semestre->getOrdreLmd()][] = $semestre;
        }
        ksort($parSemestre);

        $colonnes = count($parcours) > 1 ? $parcours : [null];
        $resultat = [];
        foreach ($parSemestre as $ordreLmd => $semestres) {
            $groupes = ['ressources' => [], 'saes' => [], 'paes' => []];
            foreach ($semestres as $semestre) {
                foreach ($semestre->getApcRessources() as $ressource) {
                    if ($ressource->getFicheAdaptationLocale() === true) {
                        continue;
                    }
                    $groupes['ressources'][] = $this->item($ressource, 'r', $semestre);
                }
                foreach ($semestre->getApcSaes() as $sae) {
                    if ($sae->getStage() === true || $sae->getFicheAdaptationLocale() === true) {
                        continue;
                    }
                    $groupes[Codification::isPae($sae) ? 'paes' : 'saes'][] = $this->item($sae, 's', $semestre);
                }
            }

            $lignes = [];
            foreach (['ressources' => 'Ressources', 'saes' => 'SAÉ', 'paes' => 'PAÉ'] as $cle => $libelle) {
                if ($groupes[$cle] === []) {
                    continue;
                }
                $lignes[] = [
                    'libelle' => $libelle,
                    'cellules' => $this->construitCellules($groupes[$cle], $colonnes, $cle !== 'paes'),
                ];
            }

            $resultat[] = ['ordre' => $ordreLmd, 'lignes' => $lignes];
        }

        return $resultat;
    }

    private function item(ApcRessource|ApcSae $matiere, string $type, Semestre $semestre): array
    {
        $liens = $matiere instanceof ApcSae ? $matiere->getApcSaeParcours() : $matiere->getApcRessourceParcours();
        $ids = [];
        foreach ($liens as $lien) {
            $ids[] = $lien->getParcours()?->getId();
        }
        if ($ids === [] && $semestre->getApcParcours() instanceof ApcParcours) {
            $ids[] = $semestre->getApcParcours()->getId();
        }

        return [
            'type' => $type,
            'id' => $matiere->getId(),
            'code' => $matiere->getCodeMatiere(),
            'libelle' => $matiere->getLibelle(),
            'ordre' => $matiere->getOrdre() ?? 0,
            'parcours' => array_values(array_unique($ids)),
        ];
    }

    /**
     * Une cellule par parcours. Une matière sans parcours apparaît dans toutes les colonnes ; seule sa
     * première occurrence est éditable pour ne pas envoyer plusieurs valeurs pour le même champ.
     */
    private function construitCellules(array $items, array $colonnes, bool $verifie): array
    {
        usort($items, static fn(array $a, array $b): int => [$a['ordre'], $a['id']] <=> [$b['ordre'], $b['id']]);

        $vus = [];
        $cellules = [];
        foreach ($colonnes as $parcours) {
            $idParcours = $parcours?->getId();
            $liste = [];
            foreach ($items as $item) {
                if ($idParcours !== null && $item['parcours'] !== [] && !in_array($idParcours, $item['parcours'], true)) {
                    continue;
                }
                $cle = $item['type'] . $item['id'];
                $item['editable'] = !isset($vus[$cle]);
                $item['partage'] = count($item['parcours']) !== 1 && count($colonnes) > 1;
                $vus[$cle] = true;
                $liste[] = $item;
            }

            $ordres = array_column($liste, 'ordre');
            $compte = array_count_values($ordres);
            $manquants = [];
            if ($verifie && $ordres !== []) {
                $manquants = array_values(array_diff(range(1, max($ordres)), $ordres));
            }
            $doublons = $verifie ? array_keys(array_filter($compte, static fn(int $n): bool => $n > 1)) : [];

            foreach ($liste as &$item) {
                $item['doublon'] = in_array($item['ordre'], $doublons, true);
            }
            unset($item);

            $cellules[] = ['items' => $liste, 'manquants' => $manquants, 'doublons' => $doublons];
        }

        return $cellules;
    }
}
