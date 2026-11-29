<?php
/*
 * Copyright (c) 2021. | David Annebicque | IUT de Troyes  - All Rights Reserved
 * @file /Users/davidannebicque/htdocs/intranetV3/src/Controller/administration/apc/ApcRessourceController.php
 * @author davidannebicque
 * @project intranetV3
 * @lastUpdate 19/05/2021 16:40
 */

namespace App\Controller\formation;

use App\Controller\BaseController;
use App\Entity\ApcApprentissageCritique;
use App\Entity\ApcCompetence;
use App\Entity\ApcRessource;
use App\Entity\ApcRessourceApprentissageCritique;
use App\Entity\ApcRessourceCompetence;
use App\Entity\Departement;
use App\Repository\ApcApprentissageCritiqueRepository;
use App\Repository\ApcRessourceApprentissageCritiqueRepository;
use App\Repository\ApcRessourceCompetenceRepository;
use App\Repository\ApcRessourceParcoursRepository;
use App\Repository\ApcRessourceRepository;
use App\Repository\ApcSaeParcoursRepository;
use App\Repository\ApcSaeRepository;
use App\Repository\ApcSaeRessourceRepository;
use App\Repository\SemestreRepository;
use App\Utils\Convert;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route("/formation/api/ressource", name:"formation_")]
class ApcAjaxRessourceController extends BaseController
{
    #[Route("/ajax-ac", name: "apc_ressources_ajax_ac", options: ["expose" => true], methods: ["POST"])]
    public function ajaxAc(
        SemestreRepository $semestreRepository,
        ApcRessourceApprentissageCritiqueRepository $apcRessourceApprentissageCritiqueRepository,
        ApcApprentissageCritiqueRepository $apcApprentissageCritiqueRepository,
        Request $request
    ): Response {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        $semestre = $semestreRepository->find($parametersAsArray['semestre']);
        $competences = $parametersAsArray['competences'];
        if (null !== $semestre && count($competences) > 0) {
            if (null !== $parametersAsArray['ressource']) {
                $tabAcSae = $apcRessourceApprentissageCritiqueRepository->findArrayIdAc($parametersAsArray['ressource']);
            } else {
                $tabAcSae = [];
            }

            $datas = $apcApprentissageCritiqueRepository->findBySemestreAndCompetences($semestre->getAnnee(),
                $competences);

            $t = [];
            $t['competences'] = [];
            foreach ($datas as $d) {
                $b = [];

                $b['id'] = $d->getId();
                $b['libelle'] = $d->getLibelle();
                $b['code'] = $d->getCode();
                $b['checked'] = in_array($d->getId(), $tabAcSae);

                if (null !== $d->getNiveau()) {
                    $key = $d->getNiveau()->getCompetence();
                    if ( null !== $key && !array_key_exists($key->getId(),
                            $t)) {
                        $t[$key->getId()] = [];
                    }

                    $t[$key->getId()][] = $b;
                }
            }

            return $this->json($t);
        }

        return $this->json(false);
    }

    #[Route("/ajax-sae", name: "apc_sae_ajax", options: ["expose" => true], methods: ["POST"])]
    public function ajaxSae(
        SemestreRepository $semestreRepository,
        ApcSaeRessourceRepository $apcSaeRessourceRepository,
        ApcSaeParcoursRepository $apcSaeParcoursRepository,
        ApcSaeRepository $apcSaeRepository,
        Request $request
    ): Response {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        $semestre = $semestreRepository->find($parametersAsArray['semestre']);
        if (null !== $semestre) {
            if (null !== $parametersAsArray['ressource']) {
                $tabAcSae = $apcSaeRessourceRepository->findArrayIdSae($parametersAsArray['ressource']);
            } else {
                $tabAcSae = [];
            }




            if ($semestre->getVersion()->getDepartement()->getTypeStructure() === Departement::TYPE3) {
                // si type 3, fait sur l'ordre de tous les parcours et pas juste un semestre
                $allParcours = $semestre->getVersion()->getApcParcours();
                $datas = [];
                foreach ($allParcours as $parcours) {
                    $precDatas = $apcSaeParcoursRepository->findBySemestre($semestre, $parcours);
                    foreach ($precDatas as $sae) {
                        $datas[$sae->getId()] = $sae;
                    }
                }
                $datas = array_values($datas);
            } else {
                $datas = $apcSaeRepository->findBySemestre($semestre);
            }

            $t = [];
            foreach ($datas as $d) {
                $b = [];

                $b['id'] = $d->getId();
                $b['libelle'] = $d->getLibelle();
                $b['code'] = $d->getCodeMatiere();
                $b['checked'] = in_array($d->getId(), $tabAcSae);
                $t[] = $b;
            }

            return $this->json($t);
        }

        return $this->json(false);
    }

    #[Route("/ajax-prerequis", name: "apc_prerequis_ajax", options: ["expose" => true], methods: ["POST"])]
    public function ajaxPrerequis(
        SemestreRepository $semestreRepository,
        ApcRessourceParcoursRepository $apcRessourceParcoursRepository,
        ApcRessourceRepository $apcRessourceRepository,
        Request $request
    ): Response {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        $semestre = isset($parametersAsArray['semestre']) ? $semestreRepository->find($parametersAsArray['semestre']) : null;
        $tabPrerequis = [];
        $ressource = null;

        if (null !== $semestre) {
            if (!empty($parametersAsArray['ressource'])) {
                $ressource = $apcRessourceRepository->find($parametersAsArray['ressource']);
                if ($ressource !== null) {
                    foreach ($ressource->getRessourcesPreRequises() as $rs) {
                        $tabPrerequis[] = $rs->getId();
                    }
                }
            }

            $version = $this->getVersion() ?? $semestre->getVersion();
            $semestres = $version?->getSemestres() ?? [];
            $typeStructure = $version?->getDepartement()?->getTypeStructure();
            $datas = [];

            if ($typeStructure === Departement::TYPE3) {
                $parcours = $semestre->getApcParcours();
                if ($parcours !== null) {
                    $datas = $apcRessourceParcoursRepository->findBySemestreEtPrecedent($semestre, $parcours, $semestres);
                } else {
                    $datas = $apcRessourceRepository->findBySemestreEtPrecedent($semestre, $semestres);
                }
            } else {
                $datas = $apcRessourceRepository->findBySemestreEtPrecedent($semestre, $semestres);
            }

            $t = [];
            $seenIds = [];
            foreach ($datas as $d) {
                if ($typeStructure === Departement::TYPE3 && $d instanceof ApcRessourceParcours && $d->getRessource() !== null) {
                    $targetRes = $d->getRessource();
                } elseif ($d instanceof ApcRessource) {
                    $targetRes = $d;
                } else {
                    continue;
                }

                if ($ressource !== null && $targetRes->getId() === $ressource->getId()) {
                    continue;
                }

                if (isset($seenIds[$targetRes->getId()])) {
                    continue;
                }
                $seenIds[$targetRes->getId()] = true;

                $b = [];
                $b['id'] = $targetRes->getId();
                $b['libelle'] = $targetRes->getLibelle();
                $b['code'] = $targetRes->getCodeMatiere();
                $b['checked'] = in_array($targetRes->getId(), $tabPrerequis, true);
                $t[] = $b;
            }

            return $this->json($t);
        }

        return $this->json(false);
    }

   #[Route("/ajax-parcours", name: "apc_ressouce_parcours_ajax", options: ["expose" => true], methods: ["POST"])]
    public
    function ajaxParcours(
        SemestreRepository $semestreRepository,
        ApcRessourceParcoursRepository $apcRessourceParcoursRepository,
        Request $request
    ): Response {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        $semestre = isset($parametersAsArray['semestre']) ? $semestreRepository->find($parametersAsArray['semestre']) : null;
        $version = $this->getVersion() ?? $semestre?->getVersion();
        $typeStructure = $version?->getDepartement()?->getTypeStructure();

        if (null !== $semestre && (($semestre->getOrdreLmd() > 2 && $typeStructure !== Departement::TYPE3) || $typeStructure === Departement::TYPE3)) {
            $datas = $version?->getApcParcours() ?? [];
            if (count($datas) > 0) {
                if (!empty($parametersAsArray['ressource'])) {
                    $tabRessourceParcours = $apcRessourceParcoursRepository->findArrayIdRessource($parametersAsArray['ressource']);
                } else {
                    $tabRessourceParcours = [];
                }


                $t = [];
                foreach ($datas as $d) {
                    $b = [];
                    $b['id'] = $d->getId();
                    $b['libelle'] = $d->getLibelle();
                    $b['code'] = $d->getCode();
                    $b['checked'] = in_array($d->getId(), $tabRessourceParcours);
                    $t[] = $b;
                }

                return $this->json($t);
            }
        }

        return $this->json(false);
    }

    #[Route("/{ressource}/{ac}/update_ajax", name: "apc_ressource_ac_update_ajax", options: ["expose" => true], methods: ["POST"])]
    public function updateAc(
        ApcRessourceCompetenceRepository $apcRessourceCompetenceRepository,
        ApcRessourceApprentissageCritiqueRepository $apcRessourceApprentissageCritiqueRepository,
        Request $request,
        ApcRessource $ressource,
        ApcApprentissageCritique $ac
    ): JsonResponse {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        //regarde si déjà existant
        $acRessource = $apcRessourceApprentissageCritiqueRepository->findOneBy([
            'ressource' => $ressource->getId(),
            'apprentissageCritique' => $ac->getId()
        ]);

        if ($acRessource !== null) {
            //selon la valeur, on supprime
            if ((bool)$parametersAsArray['value'] === false) {
                $this->entityManager->remove($acRessource);
            }

            //todo: vérifier si la compétence est associée et qu'il n'y a plus d'AC, donc supprimer ?
        } elseif ((bool)$parametersAsArray['value']) {
            //selon la valeur, on ajoute
            $acRessource = new ApcRessourceApprentissageCritique($ressource, $ac);
            $this->entityManager->persist($acRessource);
            //vérifier si la compétence est déjà associée dans le cas contraire, ajouter.
            $comp = $ac->getCompetence();
            if ($comp instanceof ApcCompetence) {
                $cp = $apcRessourceCompetenceRepository->findOneBy([
                    'competence' => $comp->getId(),
                    'ressource' => $ressource->getId()
                ]);
                if ($cp === null) {
                    $competence = new ApcRessourceCompetence($ressource,$comp);
                    $this->entityManager->persist($competence);
                }
            }
        }

        $this->entityManager->flush();

        return $this->json(true);
    }

    #[Route("/{ressource}/{competence}/update_coeff_ajax", name: "apc_ressource_coeff_update_ajax", options: ["expose" => true], methods: ["POST"])]
    public function updateCoeff(
        ApcRessourceCompetenceRepository $apcRessourceCompetenceRepository,
        Request $request,
        ApcRessource $ressource,
        ApcCompetence $competence
    ): JsonResponse {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        //regarde si déjà existant
        $acRessource = $apcRessourceCompetenceRepository->findOneBy([
            'ressource' => $ressource->getId(),
            'competence' => $competence->getId()
        ]);

        if ($acRessource !== null) {
            //on modifie
            $acRessource->setCoefficient(Convert::convertToFloat($parametersAsArray['valeur']));
        } else {
            //on ajoute
            $acRessource = new ApcRessourceCompetence($ressource, $competence);
            $acRessource->setCoefficient(Convert::convertToFloat($parametersAsArray['valeur']));
            $this->entityManager->persist($acRessource);

        }

        $this->entityManager->flush();

        return $this->json(true);
    }

    #[Route("/{ressource}/{type}/update_heures_ajax", name: "apc_ressource_heure_update_ajax", options: ["expose" => true], methods: ["POST"])]
    public
    function updateHeures(
        Request $request,
        ApcRessource $ressource,
        string $type
    ): JsonResponse {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        switch ($type) {
            case 'heures_totales':
                $ressource->setHeuresTotales(Convert::convertToFloat($parametersAsArray['valeur']));
                break;
            case 'heures_tp':
                $ressource->setTpPpn(Convert::convertToFloat($parametersAsArray['valeur']));
                break;
        }

        $this->entityManager->flush();

        return $this->json(true);
    }
}
