<?php
/*
 * Copyright (c) 2021. | David Annebicque | IUT de Troyes  - All Rights Reserved
 * @file /Users/davidannebicque/htdocs/intranetV3/src/Controller/administration/apc/ApcSaeController.php
 * @author davidannebicque
 * @project intranetV3
 * @lastUpdate 19/05/2021 15:55
 */

namespace App\Controller\formation;

use App\Controller\BaseController;
use App\Entity\ApcApprentissageCritique;
use App\Entity\ApcCompetence;
use App\Entity\ApcSae;
use App\Entity\ApcSaeApprentissageCritique;
use App\Entity\ApcSaeCompetence;
use App\Entity\Departement;
use App\Repository\ApcApprentissageCritiqueRepository;
use App\Repository\ApcRessourceParcoursRepository;
use App\Repository\ApcRessourceRepository;
use App\Repository\ApcSaeApprentissageCritiqueRepository;
use App\Repository\ApcSaeCompetenceRepository;
use App\Repository\ApcSaeParcoursRepository;
use App\Repository\ApcSaeRessourceRepository;
use App\Repository\SemestreRepository;
use App\Utils\Convert;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/formation/api/sae', name: 'formation_')]
class ApcAjaxSaeController extends BaseController
{
    #[Route('/ajax-ac', name: 'apc_sae_ajax_ac', options: ['expose' => true], methods: ['POST'])]
    public function ajaxAc(
        SemestreRepository                    $semestreRepository,
        ApcSaeApprentissageCritiqueRepository $apcSaeApprentissageCritiqueRepository,
        ApcApprentissageCritiqueRepository    $apcApprentissageCritiqueRepository,
        Request                               $request
    ): Response
    {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }


        $semestre = $semestreRepository->find($parametersAsArray['semestre']);
        $competences = $parametersAsArray['competences'];
        if (null !== $semestre && count($competences) > 0) {
            if (null !== $parametersAsArray['sae']) {
                $tabAcSae = $apcSaeApprentissageCritiqueRepository->findArrayIdAc($parametersAsArray['sae']);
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
                    if (null !== $key && !array_key_exists($key->getId(),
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

    #[Route('/ajax-ressources', name: 'apc_ressources_ajax', options: ['expose' => true], methods: ['POST'])]
    public function ajaxRessources(
        SemestreRepository             $semestreRepository,
        ApcRessourceParcoursRepository $apcRessourceParcoursRepository,
        ApcSaeRessourceRepository      $apcSaeRessourceRepository,
        ApcRessourceRepository         $apcRessourceRepository,
        Request                        $request
    ): Response
    {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        $semestre = $semestreRepository->find($parametersAsArray['semestre']);
        if (null !== $semestre) {
            if (null !== $parametersAsArray['sae']) {
                $tabAcSae = $apcSaeRessourceRepository->findArrayIdRessources($parametersAsArray['sae']);
            } else {
                $tabAcSae = [];
            }


            if ($semestre->getVersion()->getDepartement()->getTypeStructure() === Departement::TYPE3) {
                $allParcours = $semestre->getVersion()->getApcParcours();
                $datas = [];
                foreach ($allParcours as $parcours) {
                    $precDatas = $apcRessourceParcoursRepository->findBySemestre($semestre, $parcours);
                    foreach ($precDatas as $sae) {
                        $datas[$sae->getId()] = $sae;
                    }
                }
                $datas = array_values($datas);
            } else {
                $datas = $apcRessourceRepository->findBySemestre($semestre);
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

    #[Route('/ajax-parcours', name: 'apc_sae_parcours_ajax', options: ['expose' => true], methods: ['POST'])]
    public function ajaxParcours(
        SemestreRepository       $semestreRepository,
        ApcSaeParcoursRepository $apcSaeParcoursRepository,
        Request                  $request
    ): Response
    {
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
                if (!empty($parametersAsArray['sae'])) {
                    $tabSaeParcours = $apcSaeParcoursRepository->findArrayIdSae($parametersAsArray['sae']);
                } else {
                    $tabSaeParcours = [];
                }

                $t = [];
                foreach ($datas as $d) {
                    $b = [];
                    $b['id'] = $d->getId();
                    $b['libelle'] = $d->getLibelle();
                    $b['code'] = $d->getCode();
                    $b['checked'] = in_array($d->getId(), $tabSaeParcours);
                    $t[] = $b;
                }

                return $this->json($t);
            }
        }

        return $this->json(false);
    }

    #[Route('/{sae}/{ac}/update_ajax', name: 'apc_sae_ac_update_ajax', options: ['expose' => true], methods: ['POST'])]
    public function updateAc(
        ApcSaeCompetenceRepository            $apcSaeCompetenceRepository,
        ApcSaeApprentissageCritiqueRepository $apcSaeApprentissageCritiqueRepository,
        Request                               $request,
        ApcSae                                $sae,
        ApcApprentissageCritique              $ac
    ): JsonResponse
    {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        //regarde si déjà existant
        $acSae = $apcSaeApprentissageCritiqueRepository->findOneBy([
            'sae' => $sae->getId(),
            'apprentissageCritique' => $ac->getId()
        ]);

        if ($acSae !== null) {
            //selon la valeur, on supprime
            if ((bool)$parametersAsArray['value'] === false) {
                $this->entityManager->remove($acSae);
            }
        } elseif ((bool)$parametersAsArray['value']) {
            //selon la valeur, on ajoute
            $acSae = new ApcSaeApprentissageCritique($sae, $ac);
            $this->entityManager->persist($acSae);
            $comp = $ac->getCompetence();
            if ($comp instanceof ApcCompetence) {
                $cp = $apcSaeCompetenceRepository->findOneBy([
                    'competence' => $comp->getId(),
                    'sae' => $sae->getId()
                ]);
                if ($cp === null) {
                    $competence = new ApcSaeCompetence($sae, $comp);
                    $this->entityManager->persist($competence);
                }
            }
        }

        $this->entityManager->flush();

        return $this->json(true);
    }

    #[Route('/{sae}/{competence}/update_coeff_ajax', name: 'apc_sae_coeff_update_ajax', options: ['expose' => true], methods: ['POST'])]
    public function updateCoeff(
        ApcSaeCompetenceRepository $apcSaeCompetenceRepository,
        Request                    $request,
        ApcSae                     $sae,
        ApcCompetence              $competence
    ): JsonResponse
    {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        //regarde si déjà existant
        $acRessource = $apcSaeCompetenceRepository->findOneBy([
            'sae' => $sae->getId(),
            'competence' => $competence->getId()
        ]);


        if ($acRessource !== null) {
            //on modifie
            $acRessource->setCoefficient(Convert::convertToFloat($parametersAsArray['valeur']));
        } else {
            //on ajoute
            $acRessource = new ApcSaeCompetence($sae, $competence);
            $acRessource->setCoefficient(Convert::convertToFloat($parametersAsArray['valeur']));
            $this->entityManager->persist($acRessource);

        }

        $this->entityManager->flush();

        return $this->json(true);
    }

    #[Route('/{sae}/{type}/update_heures_ajax', name: 'apc_sae_heure_update_ajax', options: ['expose' => true], methods: ['POST'])]
    public function updateHeures(
        Request $request,
        ApcSae  $sae,
        string  $type
    ): JsonResponse
    {
        $parametersAsArray = [];
        if ($content = $request->getContent()) {
            $parametersAsArray = json_decode($content, true);
        }

        switch ($type) {
            case 'heures_totales':
                $sae->setHeuresTotales(Convert::convertToFloat($parametersAsArray['valeur']));
                break;
            case 'heures_tp':
                $sae->setTpPpn(Convert::convertToFloat($parametersAsArray['valeur']));
                break;
            case 'heures_projet':
                $sae->setProjetPpn(Convert::convertToFloat($parametersAsArray['valeur']));
                break;
        }

        $this->entityManager->flush();

        return $this->json(true);
    }
}
