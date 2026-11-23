<?php
/*
 * Copyright (c) 2021. | David Annebicque | IUT de Troyes  - All Rights Reserved
 * @file /Users/davidannebicque/htdocs/intranetV3/src/Repository/ApcRessourceRepository.php
 * @author davidannebicque
 * @project intranetV3
 * @lastUpdate 27/05/2021 06:38
 */

namespace App\Repository;

use App\Entity\Annee;
use App\Entity\ApcRessource;
use App\Entity\Semestre;
use App\Entity\Version;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @method ApcRessource|null find($id, $lockMode = null, $lockVersion = null)
 * @method ApcRessource|null findOneBy(array $criteria, array $orderBy = null)
 * @method ApcRessource[]    findAll()
 * @method ApcRessource[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class ApcRessourceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApcRessource::class);
    }

    public function findBySemestre(Semestre $semestre): mixed
    {
        return $this->getBySemestre($semestre, false);
    }

    public function findBySemestreAl(Semestre $semestre): mixed
    {
        return $this->getBySemestre($semestre, true);
    }

    public function search(?string $search)
    {
        return $this->createQueryBuilder('a')
            ->where('a.libelle LIKE :search')
            ->orWhere('a.description LIKE :search')
            ->orWhere('a.motsCles LIKE :search')
            ->orWhere('a.libelle LIKE :search')
            ->setParameter('search', '%' . $search . '%')
            ->getQuery()
            ->getResult();
    }

    public function findByVersion(Version $version)
    {
        return $this->createQueryBuilder('r')
            ->innerJoin(Semestre::class, 's', 'WITH', 's.id = r.semestre')
            ->innerJoin(Annee::class, 'a', 'WITH', 'a.id = s.annee')
            ->where('a.version = :version')
            ->andWhere('r.ficheAdaptationLocale = false')
            ->setParameter('version', $version->getId())
            ->orderBy('r.ordre', 'ASC')
            ->addOrderBy('r.codeMatiere', 'ASC')
            ->addOrderBy('r.libelle', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findByVersionAl(Version $version)
    {
        return $this->createQueryBuilder('r')
            ->innerJoin(Semestre::class, 's', 'WITH', 's.id = r.semestre')
            ->innerJoin(Annee::class, 'a', 'WITH', 'a.id = s.annee')
            ->where('a.version = :version')
            ->andWhere('r.ficheAdaptationLocale = true')
            ->setParameter('version', $version->getId())
            ->orderBy('r.ordre', 'ASC')
            ->addOrderBy('r.codeMatiere', 'ASC')
            ->addOrderBy('r.libelle', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @return mixed[][]
     */
    public function findByAnneeArray(Annee $annee): array
    {
        $query = $this->findByAnnee($annee);

        $t = [];
        foreach ($annee->getSemestres() as $semestre) {
            $t[$semestre->getOrdreLmd()] = [];
        }

        foreach ($query as $res) {
            $t[$res->getSemestre()->getOrdreLmd()][] = $res;
        }

        return $t;
    }

    public function findByAnnee(Annee $annee)
    {
        return $this->createQueryBuilder('r')
            ->innerJoin(Semestre::class, 's', 'WITH', 's.id = r.semestre')
            ->where('s.annee = :annee')
            // ->andWhere('r.ficheAdaptationLocale = false')
            ->setParameter('annee', $annee->getId())
            ->orderBy('r.semestre', 'ASC')
            ->addOrderBy('r.ordre', 'ASC')
            ->addOrderBy('r.codeMatiere', 'ASC')
            ->addOrderBy('r.libelle', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * @param array<int, Semestre>|Semestre[] $semestres
     * @return array<int, ApcRessource>
     */
    public function findBySemestreEtPrecedent(Semestre $semestre, array $semestres): array
    {
        $allowedSemestreIds = [];
        foreach ($semestres as $sem) {
            if ($semestre->canAcceptPrerequisFromSemestre($sem)) {
                $allowedSemestreIds[] = $sem->getId();
            }
        }

        if (empty($allowedSemestreIds)) {
            return [];
        }

        return $this->createQueryBuilder('r')
            ->where('r.semestre IN (:semestres)')
            ->setParameter('semestres', $allowedSemestreIds)
            ->orderBy('r.semestre', 'ASC')
            ->addOrderBy('r.ordre', 'ASC')
            ->addOrderBy('r.codeMatiere', 'ASC')
            ->addOrderBy('r.libelle', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findOrdreMax(Semestre $semestre): array|float|int|string
    {
        return $this->createQueryBuilder('r')
            ->select('MAX(r.ordre) as ordreMax')
            ->where('r.semestre = :semestre')
            ->setParameter('semestre', $semestre->getId())
            ->getQuery()
            ->getScalarResult();
    }


    /**
     * @return mixed[]
     */

    public function findByVersionArray(Version $version): array
    {
        $ressources = $this->findByVersion($version);
        $tab = [];
        foreach ($ressources as $res) {
            $tab[$res->getCodeMatiere()] = $res;
        }

        return $tab;
    }


    private function getBySemestre(Semestre $semestre, bool $al): mixed
    {
        return $this->createQueryBuilder('r')
            ->where('r.semestre = :semestre')
            ->andWhere('r.ficheAdaptationLocale = :al')
            ->setParameter('semestre', $semestre->getId())
            ->setParameter('al', $al)
            ->orderBy('r.ordre', 'ASC')
            ->addOrderBy('r.codeMatiere', 'ASC')
            ->addOrderBy('r.libelle', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findPPP()
    {
        return $this->createQueryBuilder('res')
            ->where('res.libelle LIKE :t1')
            ->andWhere('res.libelle LIKE :t2')
            ->andWhere('res.libelle LIKE :t3')
            ->orWhere('res.libelle LIKE :t4')
            ->setParameter('t1', '%rofessionnel%')
            ->setParameter('t2', '%rojet%')
            ->setParameter('t3', '%ersonnel%')
            ->setParameter('t4', '%PPP%')
            ->getQuery()
            ->getResult();
    }

    public function findBySemestreArray(Semestre $semestre)
    {
        return $this->createQueryBuilder('r')
            ->where('r.semestre = :semestre')
            ->andWhere('r.ficheAdaptationLocale = false')
            ->setParameter('semestre', $semestre->getId())
            ->addOrderBy('r.ordre', 'ASC')
            ->addOrderBy('r.codeMatiere', 'ASC')
            ->addOrderBy('r.libelle', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findByDD(): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.libelle LIKE :t1')
            ->orWhere('r.description LIKE :t1')
            ->orWhere('r.motsCles LIKE :t1')
            ->orwhere('r.libelle LIKE :t2')
            ->orWhere('r.description LIKE :t2')
            ->orWhere('r.motsCles LIKE :t2')
            ->setParameter('t1', '%urable%')
            ->setParameter('t2', '%éco-%')
            ->getQuery()
            ->getResult();
    }

    public function findByKeywords(array $keywords): array
    {
        $query = $this->createQueryBuilder('r');

        foreach ($keywords as $keyword) {
            $query->orWhere('r.libelle LIKE :t1')
                ->orWhere('r.description LIKE :t1')
                ->orWhere('r.motsCles LIKE :t1')
                ->setParameter('t1', mb_strtolower($keyword));
        }

        return $query->getQuery()
            ->getResult();
    }

    public function findBySigleVersion(string $sigle, ?int $annee = null): array
    {
        $qb = $this->createQueryBuilder('r')
            ->innerJoin(Semestre::class, 's', 'WITH', 's.id = r.semestre')
            ->innerJoin(Annee::class, 'a', 'WITH', 'a.id = s.annee')
            ->innerJoin('a.version', 'v')
            ->innerJoin('v.departement', 'd')
            ->where('d.sigle = :departement')
            ->andWhere('r.ficheAdaptationLocale = false')
            ->setParameter('departement', $sigle);

        if ($annee !== null) {
            $qb->andWhere('v.annee = :annee')
                ->setParameter('annee', $annee);
        }

        return $qb->orderBy('r.ordre', 'ASC')
            ->addOrderBy('r.codeMatiere', 'ASC')
            ->addOrderBy('r.libelle', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function findRessourceIA(): array
    {
        return $this->createQueryBuilder('a')
            ->where('a.isRessourceIA = :val')
            ->setParameter('val', true)
            ->getQuery()
            ->getResult();
    }

    public function countBySemestre(Semestre $semestre)
    {
        return $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->where('c.semestre = :semestre')
            ->setParameter('semestre', $semestre->getId())
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findRessourceTeds()
    {
        return $this->createQueryBuilder('a')
            ->where('a.isRessourceTEDS = :val')
            ->setParameter('val', true)
            ->getQuery()
            ->getResult();
    }
}
