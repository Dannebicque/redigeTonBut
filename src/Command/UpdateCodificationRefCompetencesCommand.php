<?php

namespace App\Command;

use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use App\Utils\Codification;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:update-codification-ref',
    description: 'Mise à jour de la codification des spécialités pour le référentiel de compétences',
)]
class UpdateCodificationRefCompetencesCommand extends Command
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
            ->addArgument('specialite', InputArgument::REQUIRED, 'Sigle de la spécialité')
            ->addArgument('version', InputArgument::OPTIONAL, 'Année de version du PN', 2027)
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $specialiteSigle = $input->getArgument('specialite');
        $anneeVersion = (int) $input->getArgument('version');

        $departement = $this->departementRepository->findOneBy(['sigle' => $specialiteSigle]);
        if ($departement === null) {
            $io->error(sprintf('Spécialité "%s" inexistante.', $specialiteSigle));

            return Command::FAILURE;
        }

        $version = $this->versionRepository->findOneByAnneeAndDepartement($departement, $anneeVersion);
        if ($version === null) {
            $io->error(sprintf(
                'Version %d introuvable pour la spécialité %s.',
                $anneeVersion,
                $specialiteSigle
            ));

            return Command::FAILURE;
        }

        foreach ($version->getApcCompetences() as $competence) {
            foreach ($competence->getApcComposanteEssentielles() as $compEss) {
                $compEss->setCode(Codification::codeComposanteEssentielle($compEss));
            }

            foreach ($competence->getApcNiveaux() as $apcNiveau) {
                foreach ($apcNiveau->getApcApprentissageCritiques() as $ac) {
                    $ac->setCode(Codification::codeApprentissageCritique($ac));
                }
            }
        }

        $this->entityManager->flush();

        $io->success(sprintf(
            'Codification des compétences mise à jour pour %s (version %d).',
            $departement->getSigle(),
            $anneeVersion
        ));

        return Command::SUCCESS;
    }
}
