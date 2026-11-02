<?php

namespace App\Utils;

use App\Entity\ApcApprentissageCritique;
use App\Entity\ApcCompetence;
use App\Entity\ApcComposanteEssentielle;
use App\Entity\ApcRessource;
use App\Entity\ApcSae;
use App\Entity\Departement;
use App\Entity\Semestre;

class Codification
{
    private const int DECALAGE_ORDRE_PAE = 10;

    //todo: si un seul parcours ne pas mettre le préfixe sur les codifs ?
    public static function codeRessource(ApcRessource $apcRessource, $parcours) : string
    {
        return 'R'.$apcRessource->getSemestre()?->getOrdreLmd().'.'.self::codeParcoursRessource($apcRessource, $parcours).self::codeSurDeuxChiffres($apcRessource->getOrdre());
    }

    public static function codeComposanteEssentielle(ApcComposanteEssentielle $apcComposanteEssentielle) : string
    {
        return 'CE'.$apcComposanteEssentielle->getCompetence()?->getNumero().'.'.self::codeSurDeuxChiffres($apcComposanteEssentielle->getOrdre());
    }

    public static function codeApprentissageCritique(ApcApprentissageCritique $apcApprentissageCritique) : string
    {
        return 'AC'.$apcApprentissageCritique->getNiveau()?->getAnnee()?->getOrdre().$apcApprentissageCritique->getCompetence()?->getNumero().'.'.self::codeSurDeuxChiffres($apcApprentissageCritique->getOrdre()).self::codeParcoursAc($apcApprentissageCritique);
    }

    public static function codeUe(ApcCompetence $apcCompetence, Semestre $semestre) : string
    {
        // juste pour affichage
        return 'UE'.$semestre->getOrdreLmd().'.'.$apcCompetence->getNumero();
    }

    public static function isPae(ApcSae $apcSae): bool
    {
        return $apcSae->getPortfolio() === true && (str_contains($apcSae->getLibelleCourt(), 'PAÉ') || str_contains($apcSae->getLibelleCourt(), 'PAE'));
    }

    public static function codeSae(ApcSae $apcSae, $parcours) : string
    {
        if (self::isPae($apcSae)) {
            //pour les PAE pas de code parcours self::codeParcoursSae($parcours).
            return 'PAÉ '.$apcSae->getSemestre()?->getOrdreLmd().'.'.self::codeSurDeuxChiffres($apcSae->getOrdre());
        }

        if ($apcSae->getStage() === true) {
            $texte =  'STAGE.'.self::codeParcoursSae($apcSae, $parcours);
            return substr($texte, 0, -1);
        }


        return 'SAÉ '.$apcSae->getSemestre()?->getOrdreLmd().'.'.self::codeParcoursSae($apcSae, $parcours).self::codeSurDeuxChiffres($apcSae->getOrdre());
    }

    /**
     * Renumérote (ordre) les ressources ou SAÉ d'un semestre pour que la suite soit continue
     * pour chaque parcours, d'après ce que ce parcours voit réellement.
     * - matière commune (aucun parcours, tous, ou version à un seul parcours) : numéro suivant le plus
     *   haut compteur de tous les parcours ;
     * - matière partagée par une partie des parcours : numéro suivant le plus haut compteur de ces parcours ;
     * - matière d'un seul parcours : numéro suivant le compteur de ce parcours.
     * - fiches d'adaptation locale : exclues de la suite officielle, numérotées à la fin (après toutes les autres).
     * L'ordre relatif d'origine (ordre puis id) est conservé dans chaque catégorie.
     *
     * @param iterable<ApcRessource|ApcSae> $matieres
     *
     * @return int nombre de matières dont l'ordre a changé
     */
    public static function renumerote(iterable $matieres): int
    {
        $matieres = is_array($matieres) ? $matieres : iterator_to_array($matieres, false);
        if ($matieres === []) {
            return 0;
        }

        $adaptationLocale = array_values(array_filter($matieres, static fn(ApcRessource|ApcSae $m): bool => $m->getFicheAdaptationLocale() === true));
        $officielles = array_values(array_filter($matieres, static fn(ApcRessource|ApcSae $m): bool => $m->getFicheAdaptationLocale() !== true));

        $tousParcours = [];
        foreach ($matieres[0]->getVersion()?->getApcParcours() ?? [] as $parcours) {
            $tousParcours[] = $parcours->getId();
        }

        $communes = [];
        $partagees = [];
        $uniques = [];
        foreach ($officielles as $matiere) {
            $liens = $matiere instanceof ApcSae ? $matiere->getApcSaeParcours() : $matiere->getApcRessourceParcours();
            $ids = [];
            foreach ($liens as $lien) {
                $ids[] = $lien->getParcours()?->getId() ?? 0;
            }
            $ids = array_values(array_unique($ids));

            if ($ids === [] || count($tousParcours) <= 1 || count(array_diff($tousParcours, $ids)) === 0) {
                $communes[] = $matiere;
            } elseif (count($ids) === 1) {
                $uniques[] = [$matiere, $ids];
            } else {
                $partagees[] = [$matiere, $ids];
            }
        }

        $tri = static fn(ApcRessource|ApcSae $a, ApcRessource|ApcSae $b): int => [$a->getOrdre() ?? 0, $a->getId()] <=> [$b->getOrdre() ?? 0, $b->getId()];
        $triPaire = static fn(array $a, array $b): int => [count($b[1])] <=> [count($a[1])] ?: $tri($a[0], $b[0]);
        usort($communes, $tri);
        usort($partagees, $triPaire);
        usort($uniques, static fn(array $a, array $b): int => $tri($a[0], $b[0]));

        $nb = 0;

        $numero = 0;
        foreach ($communes as $matiere) {
            $numero++;
            $nb += self::appliqueOrdre($matiere, $numero);
        }
        $compteurs = array_fill_keys($tousParcours, $numero);

        foreach (array_merge($partagees, $uniques) as [$matiere, $ids]) {
            $numero = 1 + max(array_map(static fn(int $id): int => $compteurs[$id] ?? 0, $ids));
            foreach ($ids as $id) {
                $compteurs[$id] = $numero;
            }
            $nb += self::appliqueOrdre($matiere, $numero);
        }

        // Les fiches d'adaptation locale sortent de la codification officielle : numérotées après toutes les autres.
        usort($adaptationLocale, $tri);
        $dernier = max([0, $numero, ...array_values($compteurs)]);
        foreach ($adaptationLocale as $matiere) {
            $dernier++;
            $nb += self::appliqueOrdre($matiere, $dernier);
        }

        return $nb;
    }

    /**
     * Les PAÉ sont numérotés d'après la compétence concernée décalé de 10 pour passer après les SAÉ (c1 => 11, c2 => 12...).
     * Retourne null si la PAÉ n'est rattachée à aucune compétence numérotée.
     */
    public static function ordrePae(ApcSae $apcSae): ?int
    {
        $numeros = [];
        foreach ($apcSae->getApcSaeCompetences() as $apcSaeCompetence) {
            $numero = $apcSaeCompetence->getCompetence()?->getNumero();
            if ($numero !== null) {
                $numeros[] = $numero;
            }
        }

        return $numeros === [] ? null : self::DECALAGE_ORDRE_PAE + min($numeros);
    }

    private static function appliqueOrdre(ApcRessource|ApcSae $matiere, int $ordre): int
    {
        if ($matiere->getOrdre() === $ordre) {
            return 0;
        }

        $matiere->setOrdre($ordre);

        return 1;
    }

    private static function codeSurDeuxChiffres(?int $ordre): string|int
    {
        if ($ordre < 10) {
            return '0'.$ordre;
        }

        return $ordre;
    }

    private static function codeParcoursAc(ApcApprentissageCritique $apcApprentissageCritique): ?string
    {
        $nbParcoursAC = $apcApprentissageCritique->getNiveau()?->getApcParcoursNiveaux();
        $nbParcoursComp = $apcApprentissageCritique->getCompetence()?->getVersion()?->getApcParcours();
        if ( $apcApprentissageCritique->getCompetence()?->getVersion()?->getDepartement()?->getTypeStructure() === Departement::TYPE1 && count($nbParcoursComp) !== count($nbParcoursAC))
        {
            if (count($nbParcoursAC) === 1) {
                return $nbParcoursAC[0]->getParcours()?->getCode();
            }
        }
        return null;
    }

    private static function codeParcoursSae(ApcSae $apcSae, $parcours): ?string
    {
        if ($parcours !== null && count($parcours) === 1 && !self::hasSingleParcours($apcSae)) {
            return $parcours[0]->getParcours()->getCode().'.';
        }
        return null;
    }

    private static function codeParcoursRessource(ApcRessource $apcRessource, $parcours): ?string
    {
        if ($parcours !== null && count($parcours) === 1 && !self::hasSingleParcours($apcRessource)) {
            return $parcours[0]->getParcours()->getCode().'.';
        }
        return null;
    }

    private static function hasSingleParcours(ApcSae|ApcRessource $matiere): bool
    {
        return $matiere->getVersion()?->getApcParcours()->count() === 1;
    }

}
