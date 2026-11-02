<?php

namespace App\Command;

use App\Entity\ApcSae;
use App\Entity\Semestre;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use App\Utils\Codification;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:update-codification',
    description: 'Mise à jour de la codification des spécialités',
)]
class UpdateCodificationCommand extends Command
{
    private DepartementRepository $departementRepository;

    private VersionRepository $versionRepository;

    private EntityManagerInterface $entityManager;

    public function __construct(
        DepartementRepository $departementRepository,
        VersionRepository $versionRepository,
        EntityManagerInterface $entityManager
    ) {
        $this->departementRepository = $departementRepository;
        $this->versionRepository = $versionRepository;
        $this->entityManager = $entityManager;

        parent::__construct();
    }


    protected function configure(): void
    {
        $this
            ->addArgument('specialite', InputArgument::OPTIONAL, 'Sigle de la spécialité')
            ->addArgument('version', InputArgument::OPTIONAL, 'Année de version du PN', 2027)
            ->addOption('no-renumerotation', null, InputOption::VALUE_NONE, 'Ne pas renuméroter les ordres avant de recoder')
            ->addOption('force-renumerotation', null, InputOption::VALUE_NONE, 'Renumérote même si la codification de la version est figée (page GT)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulation : aucune écriture en base')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $specialiteSigle = $input->getArgument('specialite');
        $anneeVersion = (int) $input->getArgument('version');

        if (is_string($specialiteSigle) && $specialiteSigle !== '') {
            $departement = $this->departementRepository->findOneBy(['sigle' => $specialiteSigle]);
            if ($departement === null) {
                $io->error(sprintf('Spécialité "%s" inexistante.', $specialiteSigle));

                return Command::FAILURE;
            }

            $version = $this->versionRepository->findOneByAnneeAndDepartement($departement, $anneeVersion);
            if ($version === null) {
                $io->error(sprintf('Version %d introuvable pour la spécialité %s.', $anneeVersion, $specialiteSigle));

                return Command::FAILURE;
            }

            $versions = [$version];
        } else {
            $versions = $this->versionRepository->findByVersion($anneeVersion);
            if ($versions === []) {
                $io->warning(sprintf('Aucune spécialité trouvée pour la version %d.', $anneeVersion));

                return Command::FAILURE;
            }
        }

        $renumeroteDemande = !$input->getOption('no-renumerotation');
        $forcer = (bool) $input->getOption('force-renumerotation');
        $dryRun = (bool) $input->getOption('dry-run');
        $nbOrdres = 0;

        foreach ($versions as $version) {
            $departement = $version->getDepartement();
            if ($departement === null) {
                continue;
            }

            $renumerote = $renumeroteDemande;
            if ($renumerote && $version->isCodificationFigee() && !$forcer) {
                $renumerote = false;
                $io->warning(sprintf('Codification figée pour %s : ordres conservés (--force-renumerotation pour passer outre).', $departement->getSigle()));
            }

            $io->note(sprintf(
                'Mise à jour de la codification pour %s (version %d).',
                $departement->getLibelle(),
                $anneeVersion
            ));

            /** @var Semestre $semestre */
            foreach ($version->getSemestres() as $semestre) {
                if ($renumerote) {
                    $nbOrdres += Codification::renumerote($semestre->getApcRessources());
                    // les PAÉ prennent le numéro de leur compétence, les stages ne sont pas numérotés
                    $saes = $semestre->getApcSaes()->filter(static fn(ApcSae $sae) => $sae->getStage() !== true);
                    $nbOrdres += Codification::renumerote($saes->filter(static fn(ApcSae $sae) => !Codification::isPae($sae)));
                    foreach ($saes->filter(static fn(ApcSae $sae) => Codification::isPae($sae)) as $pae) {
                        $ordrePae = Codification::ordrePae($pae);
                        if ($ordrePae === null) {
                            $io->warning(sprintf('PAÉ "%s" (id %d) sans compétence : ordre conservé.', $pae->getLibelleCourt(), $pae->getId()));
                            continue;
                        }
                        if ($pae->getOrdre() !== $ordrePae) {
                            $pae->setOrdre($ordrePae);
                            $nbOrdres++;
                        }
                    }
                }

                foreach ($semestre->getApcRessources() as $ressource) {
                    $ressource->setCodeMatiere(Codification::codeRessource(
                        $ressource,
                        $ressource->getApcRessourceParcours()
                    ));
                }

                foreach ($semestre->getApcSaes() as $sae) {
                    $sae->setCodeMatiere(Codification::codeSae(
                        $sae,
                        $sae->getApcSaeParcours()
                    ));
                }
            }
        }

        if ($dryRun) {
            $this->entityManager->clear();
            $io->success(sprintf('Simulation terminée (%d ordres modifiés), rien n\'a été enregistré.', $nbOrdres));

            return Command::SUCCESS;
        }

        $this->entityManager->flush();

        $io->success(sprintf('Codification mise à jour (%d ordres modifiés).', $nbOrdres));

        return Command::SUCCESS;
    }
}
