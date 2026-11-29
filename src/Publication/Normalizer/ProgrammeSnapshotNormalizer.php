<?php

declare(strict_types=1);

namespace App\Publication\Normalizer;

use App\DTO\Caracteristique;
use App\DTO\Secondaire;
use App\DTO\Tertiaire;
use App\Entity\Annee;
use App\Entity\ApcApprentissageCritique;
use App\Entity\ApcCompetence;
use App\Entity\ApcCompetenceSemestre;
use App\Entity\ApcComposanteEssentielle;
use App\Entity\ApcNiveau;
use App\Entity\ApcParcours;
use App\Entity\ApcParcoursNiveau;
use App\Entity\ApcRessource;
use App\Entity\ApcRessourceApprentissageCritique;
use App\Entity\ApcRessourceCompetence;
use App\Entity\ApcRessourceParcours;
use App\Entity\ApcSae;
use App\Entity\ApcSaeApprentissageCritique;
use App\Entity\ApcSaeCompetence;
use App\Entity\ApcSaeParcours;
use App\Entity\ApcSaeRessource;
use App\Entity\ApcSituationProfessionnelle;
use App\Entity\Departement;
use App\Entity\Semestre;
use App\Entity\Version;
use App\Publication\Dto\PublishedProgrammeDto;

/**
 * Normalise une entité Version d'ORéBUT vers un DTO public strictement filtré par liste blanche.
 *
 * Exclut systématiquement :
 * - les ressources et SAÉ d'adaptation locale (`ficheAdaptationLocale === true`)
 * - les champs privés (`commentaire`, `User`, `Argumentaire`, `QapesSae`, verrous internes)
 * - les identifiants SQL auto-incrémentés en tant qu'identifiants publics.
 */
final class ProgrammeSnapshotNormalizer
{
    public function __construct(
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly StableIdentifierFactory $identifierFactory,
    ) {
    }

    public function normalize(Version $version): PublishedProgrammeDto
    {
        $departement = $version->getDepartement();
        if (!$departement instanceof Departement) {
            throw new \InvalidArgumentException('La version ne possède pas de département associé.');
        }

        $versionAnnee = (int) ($version->getAnnee() ?? 2021);
        $primarySlug = $this->slugResolver->resolvePrimarySlug($departement);
        $versionSlug = $this->slugResolver->resolveCanonicalSlug($departement, $versionAnnee);
        $versionSigle = $this->slugResolver->resolveVersionSigle($departement, $versionAnnee);
        $aliases = $this->slugResolver->getAliases($departement, $versionAnnee);
        $programmeUrn = $this->identifierFactory->programmeUrn($versionSlug, $versionAnnee);

        $isSecondaire = $departement->isSecondaire();
        $nbHeuresTotal = $isSecondaire ? Secondaire::NB_HEURES_TOTAL : Tertiaire::NB_HEURES_TOTAL;
        $nbHeuresTpMin = $isSecondaire ? Secondaire::NB_HEURES_TP : Tertiaire::NB_HEURES_TP;
        $heuresAdaptationMax = (int) round($nbHeuresTotal * Caracteristique::POURCENTAGE_ADAPTATION / 100);

        $specialite = [
            'id' => $this->identifierFactory->specialiteUrn($primarySlug),
            'primary_slug' => $primarySlug,
            'slug' => $versionSlug,
            'aliases' => $aliases,
            'sigle' => $versionSigle,
            'db_sigle' => (string) $departement->getSigle(),
            'libelle' => (string) $departement->getLibelle(),
            'numero_annexe' => $departement->getNumeroAnnexe(),
            'type_departement' => (string) $departement->getTypeDepartement(),
            'type_structure' => (string) $departement->getTypeStructure(),
            'version_annee' => $versionAnnee,
            'version_libelle' => (string) ($version->getLibelle() ?? ('PN ' . $versionAnnee)),
            'presentation' => $this->normalizeNullableText($version->getTextePresentation()),
            'caracteristiques_diplome' => [
                'heures_enseignement_total' => $nbHeuresTotal,
                'heures_projet_tutore' => Caracteristique::NB_HEURES_PROJET,
                'heures_tp_min' => $nbHeuresTpMin,
                'pourcentage_adaptation_locale_max' => Caracteristique::POURCENTAGE_ADAPTATION,
                'heures_adaptation_locale_max' => $heuresAdaptationMax,
                'alternance_heures_entreprise' => [
                    'but1' => $version->getAltBut1(),
                    'but2' => $version->getAltBut2(),
                    'but3' => $version->getAltBut3(),
                ],
            ],
        ];

        // 1. Parcours indexés par ID SQL interne (jamais exposé publiquement)
        $parcoursEntities = iterator_to_array($version->getApcParcours());
        usort($parcoursEntities, static function (ApcParcours $a, ApcParcours $b): int {
            $cmp = ($a->getOrdre() ?? 0) <=> ($b->getOrdre() ?? 0);

            return $cmp !== 0 ? $cmp : strcmp((string) $a->getCode(), (string) $b->getCode());
        });

        /** @var array<int, string> $parcoursUrnByObj */
        $parcoursUrnByObj = [];
        /** @var array<int, string> $parcoursUrnByDbId */
        $parcoursUrnByDbId = [];
        /** @var array<string, array<int, list<string>>> $parcoursNiveauxByYear */
        $parcoursNiveauxByYear = [];

        foreach ($parcoursEntities as $parcours) {
            $objId = spl_object_id($parcours);
            $code = trim((string) ($parcours->getCode() ?? 'P' . ($parcours->getOrdre() ?? 1)));
            $urn = $this->identifierFactory->parcoursUrn($versionSlug, $versionAnnee, $code);
            $parcoursUrnByObj[$objId] = $urn;
            if ($parcours->getId() !== null) {
                $parcoursUrnByDbId[$parcours->getId()] = $urn;
            }
            $parcoursNiveauxByYear[$urn] = [];
        }

        // 2. Compétences, CE, SP, Niveaux, AC
        $competenceEntities = iterator_to_array($version->getApcCompetences());
        usort($competenceEntities, static function (ApcCompetence $a, ApcCompetence $b): int {
            $cmp = ($a->getNumero() ?? 0) <=> ($b->getNumero() ?? 0);

            return $cmp !== 0 ? $cmp : (($a->getNumeroIdentifiant() ?? 0) <=> ($b->getNumeroIdentifiant() ?? 0));
        });

        /** @var array<int, string> $competenceUrnByObj */
        $competenceUrnByObj = [];
        /** @var array<string, int> $competenceOrdreByUrn */
        $competenceOrdreByUrn = [];
        /** @var array<int, string> $acUrnByObj */
        $acUrnByObj = [];

        $competencesNormalized = [];
        $compFallbackIndex = 1;
        foreach ($competenceEntities as $competence) {
            $compNum = $competence->getNumero() ?? $compFallbackIndex;
            ++$compFallbackIndex;
            $compUrn = $this->identifierFactory->competenceUrn($versionSlug, $versionAnnee, $compNum);
            $competenceUrnByObj[spl_object_id($competence)] = $compUrn;
            $competenceOrdreByUrn[$compUrn] = $compNum;

            // Composantes essentielles
            $ceEntities = iterator_to_array($competence->getApcComposanteEssentielles());
            usort($ceEntities, static function (ApcComposanteEssentielle $a, ApcComposanteEssentielle $b): int {
                $cmp = ($a->getOrdre() ?? 0) <=> ($b->getOrdre() ?? 0);

                return $cmp !== 0 ? $cmp : strcmp((string) $a->getCode(), (string) $b->getCode());
            });
            $cesNormalized = [];
            $ceIndex = 1;
            foreach ($ceEntities as $ce) {
                $ceOrdre = $ce->getOrdre() ?? $ceIndex;
                $ceCode = trim((string) ($ce->getCode() ?? sprintf('CE%d.%02d', $compNum, $ceOrdre)));
                if ($ceCode === '') {
                    $ceCode = sprintf('CE%d.%02d', $compNum, $ceOrdre);
                }
                $cesNormalized[] = [
                    'id' => $this->identifierFactory->composanteEssentielleUrn($versionSlug, $versionAnnee, $ceCode),
                    'code' => $ceCode,
                    'ordre' => $ceOrdre,
                    'libelle' => trim((string) $ce->getLibelle()),
                ];
                ++$ceIndex;
            }

            // Situations professionnelles
            $spEntities = iterator_to_array($competence->getApcSituationProfessionnelles());
            usort($spEntities, static fn (ApcSituationProfessionnelle $a, ApcSituationProfessionnelle $b): int => ($a->getId() ?? 0) <=> ($b->getId() ?? 0));
            $spsNormalized = [];
            $spOrdre = 1;
            foreach ($spEntities as $sp) {
                $spsNormalized[] = [
                    'id' => $this->identifierFactory->situationProfessionnelleUrn($versionSlug, $versionAnnee, $compNum, $spOrdre),
                    'ordre' => $spOrdre,
                    'libelle' => trim((string) $sp->getLibelle()),
                ];
                ++$spOrdre;
            }

            // Niveaux & Apprentissages critiques
            $niveauxEntities = iterator_to_array($competence->getApcNiveaux());
            usort($niveauxEntities, static function (ApcNiveau $a, ApcNiveau $b): int {
                $cmp = ($a->getOrdre() ?? 0) <=> ($b->getOrdre() ?? 0);

                return $cmp !== 0 ? $cmp : (($a->getAnnee()?->getOrdre() ?? 0) <=> ($b->getAnnee()?->getOrdre() ?? 0));
            });

            $niveauxNormalized = [];
            foreach ($niveauxEntities as $niveau) {
                $anneeOrdre = $niveau->getAnnee()?->getOrdre() ?? $niveau->getOrdre() ?? 1;
                $niveauOrdre = $niveau->getOrdre() ?? $anneeOrdre;
                $niveauUrn = $this->identifierFactory->niveauUrn($versionSlug, $versionAnnee, $compNum, $anneeOrdre);

                $niveauParcoursUrns = [];
                foreach ($niveau->getApcParcoursNiveaux() as $pn) {
                    if (!$pn instanceof ApcParcoursNiveau) {
                        continue;
                    }
                    $parcoursObj = $pn->getParcours();
                    if ($parcoursObj instanceof ApcParcours && isset($parcoursUrnByObj[spl_object_id($parcoursObj)])) {
                        $pUrn = $parcoursUrnByObj[spl_object_id($parcoursObj)];
                        if (!in_array($pUrn, $niveauParcoursUrns, true)) {
                            $niveauParcoursUrns[] = $pUrn;
                        }
                        $parcoursNiveauxByYear[$pUrn][$anneeOrdre][] = $niveauUrn;
                    }
                }
                sort($niveauParcoursUrns);

                $acEntities = iterator_to_array($niveau->getApcApprentissageCritiques());
                usort($acEntities, static function (ApcApprentissageCritique $a, ApcApprentissageCritique $b): int {
                    $cmp = ($a->getOrdre() ?? 0) <=> ($b->getOrdre() ?? 0);

                    return $cmp !== 0 ? $cmp : strcmp((string) $a->getCode(), (string) $b->getCode());
                });

                $acsNormalized = [];
                $acFallbackIdx = 1;
                foreach ($acEntities as $ac) {
                    $acOrdre = $ac->getOrdre() ?? $acFallbackIdx;
                    ++$acFallbackIdx;
                    $acCode = trim((string) ($ac->getCode() ?? sprintf('AC%d%d.%02d', $anneeOrdre, $compNum, $acOrdre)));
                    if ($acCode === '') {
                        $acCode = sprintf('AC%d%d.%02d', $anneeOrdre, $compNum, $acOrdre);
                    }
                    $acUrn = $this->identifierFactory->apprentissageCritiqueUrn($versionSlug, $versionAnnee, $acCode);
                    $acUrnByObj[spl_object_id($ac)] = $acUrn;

                    $acsNormalized[] = [
                        'id' => $acUrn,
                        'code' => $acCode,
                        'ordre' => $acOrdre,
                        'libelle' => trim((string) $ac->getLibelle()),
                        'parcours_ids' => $niveauParcoursUrns,
                    ];
                }

                $niveauxNormalized[] = [
                    'id' => $niveauUrn,
                    'ordre' => $niveauOrdre,
                    'annee_ordre' => $niveau->getAnnee()?->getOrdre(),
                    'annee_libelle' => $niveau->getAnnee()?->getLibelle(),
                    'libelle' => trim((string) $niveau->getLibelle()),
                    'apprentissages_critiques' => $acsNormalized,
                ];
            }

            $competencesNormalized[] = [
                'id' => $compUrn,
                'slug' => 'c' . $compNum,
                'numero' => $compNum,
                'numero_identifiant' => $competence->getNumeroIdentifiant(),
                'nom_court' => trim((string) $competence->getNomCourt()),
                'libelle' => trim((string) $competence->getLibelle()),
                'couleur' => $competence->getCouleur(),
                'composantes_essentielles' => $cesNormalized,
                'situations_professionnelles' => $spsNormalized,
                'niveaux' => $niveauxNormalized,
            ];
        }

        // Finalisation des parcours avec niveaux_competences_par_annee
        $parcoursNormalized = [];
        foreach ($parcoursEntities as $parcours) {
            $code = trim((string) ($parcours->getCode() ?? 'P' . ($parcours->getOrdre() ?? 1)));
            $urn = $this->identifierFactory->parcoursUrn($versionSlug, $versionAnnee, $code);

            $yearsMap = $parcoursNiveauxByYear[$urn] ?? [];
            ksort($yearsMap);
            $niveauxParAnnee = [];
            foreach ($yearsMap as $anneeOrdre => $niveauUrns) {
                $uniqueNiveaux = array_values(array_unique($niveauUrns));
                $niveauxParAnnee[] = [
                    'annee_ordre' => (int) $anneeOrdre,
                    'niveaux_ids' => $uniqueNiveaux,
                ];
            }

            $parcoursNormalized[] = [
                'id' => $urn,
                'slug' => $this->identifierFactory->slugifyForUrl($code, 'parcours-' . ($parcours->getOrdre() ?? 1)),
                'code' => $code,
                'libelle' => trim((string) $parcours->getLibelle()),
                'ordre' => (int) ($parcours->getOrdre() ?? 1),
                'numero_identifiant' => $parcours->getNumeroIdentifiant(),
                'couleur' => $parcours->getCouleur(),
                'dispense' => (bool) ($parcours->getDispense() ?? true),
                'presentation' => $this->normalizeNullableText($parcours->getTextePresentation()),
                'modalites_particulieres' => $this->normalizeNullableText($parcours->getModalitesParticulieres()),
                'niveaux_competences_par_annee' => $niveauxParAnnee,
            ];
        }

        // 3. Années & Semestres (y compris support TYPE3 où plusieurs semestres partagent le même ordreLmd par parcours)
        $anneeEntities = iterator_to_array($version->getAnnees());
        usort($anneeEntities, static fn (Annee $a, Annee $b): int => ($a->getOrdre() ?? 0) <=> ($b->getOrdre() ?? 0));

        /** @var list<Semestre> $allSemestres */
        $allSemestres = [];
        /** @var array<int, string> $semestreUrnByObj */
        $semestreUrnByObj = [];
        /** @var array<int, ?string> $semestreParcoursCodeByObj */
        $semestreParcoursCodeByObj = [];

        $isType3 = $departement->getTypeStructure() === Departement::TYPE3;
        $anneesNormalized = [];

        foreach ($anneeEntities as $annee) {
            $anneeOrdre = (int) ($annee->getOrdre() ?? 1);
            $anneeSemestres = iterator_to_array($annee->getSemestres());
            usort($anneeSemestres, static function (Semestre $a, Semestre $b): int {
                $cmp = ($a->getOrdreLmd() ?? 0) <=> ($b->getOrdreLmd() ?? 0);
                if ($cmp !== 0) {
                    return $cmp;
                }

                return strcmp((string) $a->getApcParcours()?->getCode(), (string) $b->getApcParcours()?->getCode());
            });

            $anneeSemestreUrns = [];
            foreach ($anneeSemestres as $semestre) {
                $ordreLmd = (int) ($semestre->getOrdreLmd() ?? 1);
                $semParcours = $semestre->getApcParcours();
                $semParcoursCode = $semParcours instanceof ApcParcours
                    ? trim((string) ($semParcours->getCode() ?? 'P' . ($semParcours->getOrdre() ?? 1)))
                    : null;

                // Si TYPE3 ou si apcParcours est explicitement attaché au semestre, on désambiguïse l'URN/slug par parcours.
                $scopeParcoursCode = ($isType3 || $semParcoursCode !== null) ? $semParcoursCode : null;
                $semUrn = $this->identifierFactory->semestreUrn($versionSlug, $versionAnnee, $ordreLmd, $scopeParcoursCode);

                $semObjId = spl_object_id($semestre);
                $semestreUrnByObj[$semObjId] = $semUrn;
                $semestreParcoursCodeByObj[$semObjId] = $scopeParcoursCode;

                $allSemestres[] = $semestre;
                $anneeSemestreUrns[] = $semUrn;
            }

            $anneesNormalized[] = [
                'id' => $this->identifierFactory->anneeUrn($versionSlug, $versionAnnee, $anneeOrdre),
                'ordre' => $anneeOrdre,
                'libelle' => trim((string) ($annee->getLibelle() ?? 'BUT' . $anneeOrdre)),
                'libelle_long' => $this->normalizeNullableText($annee->getLibelleLong()),
                'semestres_ids' => $anneeSemestreUrns,
            ];
        }

        // 4. Pré-indexation Ressources & SAÉ (exclusion stricte ficheAdaptationLocale === true)
        /** @var list<ApcRessource> $ressourceEntities */
        $ressourceEntities = [];
        /** @var array<int, string> $ressourceUrnByObj */
        $ressourceUrnByObj = [];
        /** @var array<int, string> $ressourceSlugByObj */
        $ressourceSlugByObj = [];
        $seenRessourceCodes = [];

        /** @var list<ApcSae> $saeEntities */
        $saeEntities = [];
        /** @var array<int, string> $saeUrnByObj */
        $saeUrnByObj = [];
        /** @var array<int, string> $saeSlugByObj */
        $saeSlugByObj = [];
        $seenSaeCodes = [];

        foreach ($allSemestres as $semestre) {
            $ordreLmd = (int) ($semestre->getOrdreLmd() ?? 1);
            $semObjId = spl_object_id($semestre);
            $scopeParcoursCode = $semestreParcoursCodeByObj[$semObjId] ?? null;

            $semRessources = iterator_to_array($semestre->getApcRessources());
            usort($semRessources, static function (ApcRessource $a, ApcRessource $b): int {
                $cmp = ($a->getOrdre() ?? 0) <=> ($b->getOrdre() ?? 0);

                return $cmp !== 0 ? $cmp : strcmp((string) $a->getCodeMatiere(), (string) $b->getCodeMatiere());
            });

            foreach ($semRessources as $ressource) {
                if ((bool) $ressource->getFicheAdaptationLocale()) {
                    continue;
                }

                $code = trim((string) ($ressource->getCodeMatiere() ?? 'R' . $ordreLmd . '.' . ($ressource->getOrdre() ?? 1)));
                if ($code === '' || $code === '-') {
                    $code = sprintf('R%d.%02d', $ordreLmd, (int) ($ressource->getOrdre() ?? 1));
                }

                $scopeKey = ($scopeParcoursCode ?? '') . '|S' . $ordreLmd . '|' . strtoupper($code);
                $seenRessourceCodes[$scopeKey] = ($seenRessourceCodes[$scopeKey] ?? 0) + 1;
                $collisionIndex = $seenRessourceCodes[$scopeKey] > 1 ? $seenRessourceCodes[$scopeKey] : null;

                $urn = $this->identifierFactory->ressourceUrn($versionSlug, $versionAnnee, $ordreLmd, $code, $scopeParcoursCode, $collisionIndex);
                $urlSlug = $this->buildResourceOrSaeSlug($ordreLmd, $code, $scopeParcoursCode, $collisionIndex);

                $rObjId = spl_object_id($ressource);
                $ressourceUrnByObj[$rObjId] = $urn;
                $ressourceSlugByObj[$rObjId] = $urlSlug;
                $ressourceEntities[] = $ressource;
            }

            $semSaes = iterator_to_array($semestre->getApcSaes());
            usort($semSaes, static function (ApcSae $a, ApcSae $b): int {
                $cmp = ($a->getOrdre() ?? 0) <=> ($b->getOrdre() ?? 0);

                return $cmp !== 0 ? $cmp : strcmp((string) $a->getCodeMatiere(), (string) $b->getCodeMatiere());
            });

            foreach ($semSaes as $sae) {
                if ((bool) $sae->getFicheAdaptationLocale()) {
                    continue;
                }

                $code = trim((string) ($sae->getCodeMatiere() ?? 'SAE' . $ordreLmd . '.' . ($sae->getOrdre() ?? 1)));
                if ($code === '' || $code === '-') {
                    $code = sprintf('SAE%d.%02d', $ordreLmd, (int) ($sae->getOrdre() ?? 1));
                }

                $scopeKey = ($scopeParcoursCode ?? '') . '|S' . $ordreLmd . '|' . strtoupper($code);
                $seenSaeCodes[$scopeKey] = ($seenSaeCodes[$scopeKey] ?? 0) + 1;
                $collisionIndex = $seenSaeCodes[$scopeKey] > 1 ? $seenSaeCodes[$scopeKey] : null;

                $urn = $this->identifierFactory->saeUrn($versionSlug, $versionAnnee, $ordreLmd, $code, $scopeParcoursCode, $collisionIndex);
                $urlSlug = $this->buildResourceOrSaeSlug($ordreLmd, $code, $scopeParcoursCode, $collisionIndex);

                $sObjId = spl_object_id($sae);
                $saeUrnByObj[$sObjId] = $urn;
                $saeSlugByObj[$sObjId] = $urlSlug;
                $saeEntities[] = $sae;
            }
        }

        // 5. Semestres normalisés
        $semestresNormalized = [];
        foreach ($allSemestres as $semestre) {
            $ordreLmd = (int) ($semestre->getOrdreLmd() ?? 1);
            $semParcours = $semestre->getApcParcours();
            $semParcoursCode = $semParcours instanceof ApcParcours
                ? trim((string) ($semParcours->getCode() ?? 'P' . ($semParcours->getOrdre() ?? 1)))
                : null;
            $scopeParcoursCode = ($isType3 || $semParcoursCode !== null) ? $semParcoursCode : null;

            $semUrn = $this->identifierFactory->semestreUrn($versionSlug, $versionAnnee, $ordreLmd, $scopeParcoursCode);
            $semSlug = $this->identifierFactory->semestreSlug($ordreLmd, $scopeParcoursCode);
            $parcoursUrn = ($semParcours instanceof ApcParcours && isset($parcoursUrnByObj[spl_object_id($semParcours)]))
                ? $parcoursUrnByObj[spl_object_id($semParcours)]
                : null;

            $nbLocale = (float) $semestre->getNbHeuresEnseignementLocale();
            $nbSaeLocale = (float) $semestre->getNbHeuresEnseignementSaeLocale();
            $nbRessourceSae = (float) $semestre->getNbHeuresRessourceSae();

            $ectsNormalized = [];
            foreach ($semestre->getApcCompetenceSemestres() as $cs) {
                if (!$cs instanceof ApcCompetenceSemestre) {
                    continue;
                }
                $compObj = $cs->getCompetence();
                if (!$compObj instanceof ApcCompetence || !isset($competenceUrnByObj[spl_object_id($compObj)])) {
                    continue;
                }
                $compUrn = $competenceUrnByObj[spl_object_id($compObj)];

                $ectsParParcoursRaw = $cs->getEctsParcours();
                $ectsParParcours = [];
                if (is_array($ectsParParcoursRaw)) {
                    foreach ($ectsParParcoursRaw as $rawParcoursId => $ectsValue) {
                        $pid = (int) $rawParcoursId;
                        if (isset($parcoursUrnByDbId[$pid])) {
                            $ectsParParcours[$parcoursUrnByDbId[$pid]] = (float) $ectsValue;
                        }
                    }
                    ksort($ectsParParcours);
                }

                $ectsNormalized[] = [
                    'competence_id' => $compUrn,
                    'ects' => (float) ($cs->getECTS() ?? 0.0),
                    'ects_par_parcours' => $ectsParParcours,
                ];
            }
            usort($ectsNormalized, static fn (array $a, array $b): int => ($competenceOrdreByUrn[$a['competence_id']] ?? 99) <=> ($competenceOrdreByUrn[$b['competence_id']] ?? 99));

            $semRessourceUrns = [];
            foreach ($semestre->getApcRessources() as $r) {
                if ((bool) $r->getFicheAdaptationLocale()) {
                    continue;
                }
                $rObjId = spl_object_id($r);
                if (isset($ressourceUrnByObj[$rObjId])) {
                    $semRessourceUrns[] = $ressourceUrnByObj[$rObjId];
                }
            }

            $semSaeUrns = [];
            foreach ($semestre->getApcSaes() as $s) {
                if ((bool) $s->getFicheAdaptationLocale()) {
                    continue;
                }
                $sObjId = spl_object_id($s);
                if (isset($saeUrnByObj[$sObjId])) {
                    $semSaeUrns[] = $saeUrnByObj[$sObjId];
                }
            }

            $semestresNormalized[] = [
                'id' => $semUrn,
                'slug' => $semSlug,
                'ordre_lmd' => $ordreLmd,
                'ordre_annee' => (int) ($semestre->getOrdreAnnee() ?? (($ordreLmd % 2 === 1) ? 1 : 2)),
                'libelle' => trim((string) ($semestre->getLibelle() ?? ('S' . $ordreLmd))),
                'parcours_id' => $parcoursUrn,
                'volumes_horaires_structure' => [
                    'nb_semaines' => (float) $semestre->getNbSemaines(),
                    'nb_semaines_conges' => (float) $semestre->getNbSemainesConges(),
                    'nb_semaines_stage_min' => (int) $semestre->getNbSemaineStageMin(),
                    'nb_semaines_stage_max' => (int) $semestre->getNbSemainesStageMax(),
                    'nb_demi_journees' => (float) $semestre->getNbDemiJournees(),
                    'nb_heures_ressource_sae' => $nbRessourceSae,
                    'nb_heures_projet' => (float) $semestre->getNbHeuresProjet(),
                    'pourcentage_adaptation_locale' => (float) $semestre->getPourcentageAdaptationLocale(),
                    'nb_heures_enseignement_locale' => $nbLocale,
                    'nb_heures_enseignement_sae_locale' => $nbSaeLocale,
                    'nb_heures_enseignement_ressource_national' => round(max(0.0, $nbRessourceSae - $nbLocale), 2),
                    'nb_heures_enseignement_ressource_locale' => round(max(0.0, $nbLocale - $nbSaeLocale), 2),
                    'nb_heures_tp_national' => (float) $semestre->getNbHeuresTpNational(),
                    'nb_heures_tp_locale' => (float) $semestre->getNbHeuresTpLocale(),
                ],
                'ects_par_competence' => $ectsNormalized,
                'ressources_ids' => $semRessourceUrns,
                'saes_ids' => $semSaeUrns,
            ];
        }

        // 6. Ressources normalisées
        $ressourcesNormalized = [];
        foreach ($ressourceEntities as $ressource) {
            $semestre = $ressource->getSemestre();
            $ordreLmd = (int) ($semestre?->getOrdreLmd() ?? 1);
            $semObjId = $semestre instanceof Semestre ? spl_object_id($semestre) : null;
            $scopeParcoursCode = ($semObjId !== null && isset($semestreParcoursCodeByObj[$semObjId]))
                ? $semestreParcoursCodeByObj[$semObjId]
                : ($semestre?->getApcParcours() instanceof ApcParcours ? trim((string) $semestre->getApcParcours()->getCode()) : null);
            $semUrn = ($semObjId !== null && isset($semestreUrnByObj[$semObjId]))
                ? $semestreUrnByObj[$semObjId]
                : $this->identifierFactory->semestreUrn($versionSlug, $versionAnnee, $ordreLmd, $scopeParcoursCode);

            $code = trim((string) ($ressource->getCodeMatiere() ?? 'R' . $ordreLmd . '.' . ($ressource->getOrdre() ?? 1)));
            if ($code === '' || $code === '-') {
                $code = sprintf('R%d.%02d', $ordreLmd, (int) ($ressource->getOrdre() ?? 1));
            }

            $rObjId = spl_object_id($ressource);
            $urn = $ressourceUrnByObj[$rObjId];
            $slug = $ressourceSlugByObj[$rObjId];

            $parcoursIds = [];
            foreach ($ressource->getApcRessourceParcours() as $rp) {
                if (!$rp instanceof ApcRessourceParcours) {
                    continue;
                }
                $pObj = $rp->getParcours();
                if ($pObj instanceof ApcParcours && isset($parcoursUrnByObj[spl_object_id($pObj)])) {
                    $pUrn = $parcoursUrnByObj[spl_object_id($pObj)];
                    if (!in_array($pUrn, $parcoursIds, true)) {
                        $parcoursIds[] = $pUrn;
                    }
                }
            }
            sort($parcoursIds);

            $competencesCoef = [];
            foreach ($ressource->getApcRessourceCompetences() as $rc) {
                if (!$rc instanceof ApcRessourceCompetence) {
                    continue;
                }
                $cObj = $rc->getCompetence();
                if ($cObj instanceof ApcCompetence && isset($competenceUrnByObj[spl_object_id($cObj)])) {
                    $competencesCoef[] = [
                        'competence_id' => $competenceUrnByObj[spl_object_id($cObj)],
                        'coefficient' => (float) ($rc->getCoefficient() ?? 0.0),
                    ];
                }
            }
            usort($competencesCoef, static fn (array $a, array $b): int => ($competenceOrdreByUrn[$a['competence_id']] ?? 99) <=> ($competenceOrdreByUrn[$b['competence_id']] ?? 99));

            $acIds = [];
            foreach ($ressource->getApcRessourceApprentissageCritiques() as $rac) {
                if (!$rac instanceof ApcRessourceApprentissageCritique) {
                    continue;
                }
                $acObj = $rac->getApprentissageCritique();
                if ($acObj instanceof ApcApprentissageCritique && isset($acUrnByObj[spl_object_id($acObj)])) {
                    $acUrn = $acUrnByObj[spl_object_id($acObj)];
                    if (!in_array($acUrn, $acIds, true)) {
                        $acIds[] = $acUrn;
                    }
                }
            }
            sort($acIds);

            $prerequisIds = [];
            foreach ($ressource->getRessourcesPreRequises() as $pre) {
                if ((bool) $pre->getFicheAdaptationLocale()) {
                    continue;
                }
                $preObjId = spl_object_id($pre);
                if (isset($ressourceUrnByObj[$preObjId]) && !in_array($ressourceUrnByObj[$preObjId], $prerequisIds, true)) {
                    $prerequisIds[] = $ressourceUrnByObj[$preObjId];
                }
            }
            sort($prerequisIds);

            $saesIds = [];
            foreach ($ressource->getApcSaeRessources() as $sr) {
                if (!$sr instanceof ApcSaeRessource) {
                    continue;
                }
                $sae = $sr->getSae();
                if ($sae === null || (bool) $sae->getFicheAdaptationLocale()) {
                    continue;
                }
                $sObjId = spl_object_id($sae);
                if (isset($saeUrnByObj[$sObjId]) && !in_array($saeUrnByObj[$sObjId], $saesIds, true)) {
                    $saesIds[] = $saeUrnByObj[$sObjId];
                }
            }
            sort($saesIds);

            $ressourcesNormalized[] = [
                'id' => $urn,
                'slug' => $slug,
                'code' => $code,
                'ordre' => (int) ($ressource->getOrdre() ?? 1),
                'libelle' => trim($ressource->getLibelle()),
                'libelle_court' => $this->normalizeNullableText($ressource->getLibelleCourt()),
                'semestre_id' => $semUrn,
                'description' => $this->normalizeNullableText($ressource->getDescription()),
                'mots_cles' => $this->parseKeywords($ressource->getMotsCles()),
                'volumes' => [
                    'heures_totales' => (float) $ressource->getHeuresTotales(),
                    'cm_ppn' => (float) $ressource->getCmPpn(),
                    'td_ppn' => (float) $ressource->getTdPpn(),
                    'tp_ppn' => (float) $ressource->getTpPpn(),
                    'cm_preco' => (float) ($ressource->getCmPreco() ?? 0.0),
                    'td_preco' => (float) ($ressource->getTdPreco() ?? 0.0),
                    'tp_preco' => (float) ($ressource->getTpPreco() ?? 0.0),
                ],
                'thematiques' => [
                    'ia' => (bool) $ressource->isRessourceIA(),
                    'teds' => (bool) $ressource->isRessourceTEDS(),
                    'ppp' => (bool) $ressource->isRessourcePpp(),
                    'expression' => (bool) $ressource->isRessourceExpression(),
                    'lve' => (bool) $ressource->isRessourceLve(),
                ],
                'parcours_ids' => $parcoursIds,
                'competences' => $competencesCoef,
                'apprentissages_critiques_ids' => $acIds,
                'prerequis_ressources_ids' => $prerequisIds,
                'saes_associees_ids' => $saesIds,
            ];
        }

        // 7. SAÉ normalisées
        $saesNormalized = [];
        foreach ($saeEntities as $sae) {
            $semestre = $sae->getSemestre();
            $ordreLmd = (int) ($semestre?->getOrdreLmd() ?? 1);
            $semObjId = $semestre instanceof Semestre ? spl_object_id($semestre) : null;
            $scopeParcoursCode = ($semObjId !== null && isset($semestreParcoursCodeByObj[$semObjId]))
                ? $semestreParcoursCodeByObj[$semObjId]
                : ($semestre?->getApcParcours() instanceof ApcParcours ? trim((string) $semestre->getApcParcours()->getCode()) : null);
            $semUrn = ($semObjId !== null && isset($semestreUrnByObj[$semObjId]))
                ? $semestreUrnByObj[$semObjId]
                : $this->identifierFactory->semestreUrn($versionSlug, $versionAnnee, $ordreLmd, $scopeParcoursCode);

            $code = trim((string) ($sae->getCodeMatiere() ?? 'SAE' . $ordreLmd . '.' . ($sae->getOrdre() ?? 1)));
            if ($code === '' || $code === '-') {
                $code = sprintf('SAE%d.%02d', $ordreLmd, (int) ($sae->getOrdre() ?? 1));
            }

            $sObjId = spl_object_id($sae);
            $urn = $saeUrnByObj[$sObjId];
            $slug = $saeSlugByObj[$sObjId];

            $parcoursIds = [];
            foreach ($sae->getApcSaeParcours() as $sp) {
                if (!$sp instanceof ApcSaeParcours) {
                    continue;
                }
                $pObj = $sp->getParcours();
                if ($pObj instanceof ApcParcours && isset($parcoursUrnByObj[spl_object_id($pObj)])) {
                    $pUrn = $parcoursUrnByObj[spl_object_id($pObj)];
                    if (!in_array($pUrn, $parcoursIds, true)) {
                        $parcoursIds[] = $pUrn;
                    }
                }
            }
            sort($parcoursIds);

            $competencesCoef = [];
            foreach ($sae->getApcSaeCompetences() as $sc) {
                if (!$sc instanceof ApcSaeCompetence) {
                    continue;
                }
                $cObj = $sc->getCompetence();
                if ($cObj instanceof ApcCompetence && isset($competenceUrnByObj[spl_object_id($cObj)])) {
                    $competencesCoef[] = [
                        'competence_id' => $competenceUrnByObj[spl_object_id($cObj)],
                        'coefficient' => (float) ($sc->getCoefficient() ?? 0.0),
                    ];
                }
            }
            usort($competencesCoef, static fn (array $a, array $b): int => ($competenceOrdreByUrn[$a['competence_id']] ?? 99) <=> ($competenceOrdreByUrn[$b['competence_id']] ?? 99));

            $acIds = [];
            foreach ($sae->getApcSaeApprentissageCritiques() as $sac) {
                if (!$sac instanceof ApcSaeApprentissageCritique) {
                    continue;
                }
                $acObj = $sac->getApprentissageCritique();
                if ($acObj instanceof ApcApprentissageCritique && isset($acUrnByObj[spl_object_id($acObj)])) {
                    $acUrn = $acUrnByObj[spl_object_id($acObj)];
                    if (!in_array($acUrn, $acIds, true)) {
                        $acIds[] = $acUrn;
                    }
                }
            }
            sort($acIds);

            $ressourcesIds = [];
            foreach ($sae->getApcSaeRessources() as $sr) {
                if (!$sr instanceof ApcSaeRessource) {
                    continue;
                }
                $res = $sr->getRessource();
                if ($res === null || (bool) $res->getFicheAdaptationLocale()) {
                    continue;
                }
                $rObjId = spl_object_id($res);
                if (isset($ressourceUrnByObj[$rObjId]) && !in_array($ressourceUrnByObj[$rObjId], $ressourcesIds, true)) {
                    $ressourcesIds[] = $ressourceUrnByObj[$rObjId];
                }
            }
            sort($ressourcesIds);

            $saesNormalized[] = [
                'id' => $urn,
                'slug' => $slug,
                'code' => $code,
                'ordre' => (int) ($sae->getOrdre() ?? 1),
                'libelle' => trim($sae->getLibelle()),
                'libelle_court' => $this->normalizeNullableText($sae->getLibelleCourt()),
                'semestre_id' => $semUrn,
                'description' => $this->normalizeNullableText($sae->getDescription()),
                'objectifs' => $this->normalizeNullableText($sae->getObjectifs()),
                'exemples' => $this->normalizeNullableText($sae->getExemples()),
                'portfolio' => (bool) ($sae->getPortfolio() ?? false),
                'stage' => (bool) ($sae->getStage() ?? false),
                'projet_ppn' => (float) $sae->getProjetPpn(),
                'parcours_ids' => $parcoursIds,
                'competences' => $competencesCoef,
                'apprentissages_critiques_ids' => $acIds,
                'ressources_associees_ids' => $ressourcesIds,
            ];
        }

        return new PublishedProgrammeDto(
            schemaVersion: PublishedProgrammeDto::SCHEMA_VERSION,
            id: $programmeUrn,
            specialite: $specialite,
            parcours: $parcoursNormalized,
            competences: $competencesNormalized,
            annees: $anneesNormalized,
            semestres: $semestresNormalized,
            ressources: $ressourcesNormalized,
            saes: $saesNormalized,
        );
    }

    private function buildResourceOrSaeSlug(
        int $ordreLmd,
        string $code,
        ?string $parcoursCode,
        ?int $collisionIndex,
    ): string {
        $prefix = $parcoursCode !== null && $parcoursCode !== ''
            ? $this->identifierFactory->slugifyForUrl($parcoursCode) . '-s' . $ordreLmd
            : 's' . $ordreLmd;

        $codeSlug = $this->identifierFactory->slugifyForUrl($code);
        $slug = $prefix . '-' . $codeSlug;
        if ($collisionIndex !== null && $collisionIndex > 1) {
            $slug .= '-' . $collisionIndex;
        }

        return $slug;
    }

    private function normalizeNullableText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim(str_replace("\r\n", "\n", $value));

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @return list<string>
     */
    private function parseKeywords(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $parts = preg_split('/[,;\r\n]+/', $raw);
        if (!is_array($parts)) {
            return [];
        }

        $keywords = [];
        foreach ($parts as $part) {
            $cleaned = trim($part, " \t\n\r\0\x0B.");
            if ($cleaned !== '' && !in_array($cleaned, $keywords, true)) {
                $keywords[] = $cleaned;
            }
        }

        return $keywords;
    }
}
