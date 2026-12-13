<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Configuration;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use InvalidArgumentException;
use Throwable;

/**
 * @extends ServiceEntityRepository<Configuration>
 */
class ConfigurationRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Configuration::class);
    }

    public function findByCle(string $cle): ?Configuration
    {
        return $this->findOneBy(['cle' => $cle]);
    }

    public function getDefaultVersionPn(): int
    {
        try {
            $config = $this->findByCle(Configuration::KEY_DEFAULT_VERSION_PN);
            if ($config !== null) {
                $annee = (int) $config->getValeur();
                if (in_array($annee, Configuration::ALLOWED_VERSIONS_PN, true)) {
                    return $annee;
                }
            }
        } catch (Throwable) {
            return Configuration::DEFAULT_VERSION_PN;
        }

        return Configuration::DEFAULT_VERSION_PN;
    }

    public function setDefaultVersionPn(int $annee): void
    {
        if (!in_array($annee, Configuration::ALLOWED_VERSIONS_PN, true)) {
            throw new InvalidArgumentException(sprintf('Année PN invalide : %d (attendue : 2021 ou 2027).', $annee));
        }

        $config = $this->findByCle(Configuration::KEY_DEFAULT_VERSION_PN);
        if ($config === null) {
            $config = new Configuration(
                Configuration::KEY_DEFAULT_VERSION_PN,
                (string) $annee
            );
            $config
                ->setLibelle('Année PN par défaut')
                ->setDescription('Année du programme national utilisée par défaut à l\'ouverture de session (2021 ou 2027).');
            $this->getEntityManager()->persist($config);
        } else {
            $config->setValeur((string) $annee);
        }

        $this->getEntityManager()->flush();
    }
}
