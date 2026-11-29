<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Publication\ProgrammePublication;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Service\PublicationWorkflowManager;
use App\Repository\DepartementRepository;
use App\Repository\Publication\ProgrammePublicationRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'orebut:publication:rebuild',
    description: 'Reconstruit déterministement les artefacts statiques à partir du snapshot immuable stocké en base.',
)]
final class PublicationRebuildCommand extends Command
{
    public function __construct(
        private readonly DepartementRepository $departementRepository,
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly PublicationWorkflowManager $workflowManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('specialite', 's', InputOption::VALUE_REQUIRED, 'Sigle ou slug de spécialité')
            ->addOption('annee', null, InputOption::VALUE_REQUIRED, 'Année de version (2021, 2027...)')
            ->addOption('revision', 'r', InputOption::VALUE_OPTIONAL, 'Numéro de révision (dernière révision par défaut)')
            ->addOption('output-dir', 'o', InputOption::VALUE_OPTIONAL, 'Répertoire de reconstruction cible (sinon coffre de snapshot)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $specialite = (string) $input->getOption('specialite');
        $versionAnnee = (int) $input->getOption('annee');
        $revOpt = $input->getOption('revision');
        $outputDir = $input->getOption('output-dir');

        if ($specialite === '' || $versionAnnee <= 0) {
            $io->error('Les options --specialite et --annee sont obligatoires.');

            return Command::INVALID;
        }

        $dept = $this->slugResolver->findDepartement($this->departementRepository, $specialite);
        if ($dept === null) {
            $io->error(sprintf('Spécialité introuvable : %s', $specialite));

            return Command::FAILURE;
        }

        $publication = $revOpt !== null
            ? $this->publicationRepository->findOneBy([
                'departement' => $dept,
                'versionAnnee' => $versionAnnee,
                'revision' => (int) $revOpt,
            ])
            : $this->publicationRepository->findLatestRevision($dept, $versionAnnee);

        if (!$publication instanceof ProgrammePublication) {
            $io->error(sprintf('Aucune publication trouvée pour %s %d.', (string) $dept->getSigle(), $versionAnnee));

            return Command::FAILURE;
        }

        try {
            $checksums = $this->workflowManager->rebuild(
                $publication,
                is_string($outputDir) && $outputDir !== '' ? $outputDir : null,
            );

            $io->success(sprintf(
                'Reconstruction déterministe OK pour %s (%d fichiers, snapshot=%s).',
                (string) $publication,
                count($checksums),
                substr($publication->getSnapshotSha256(), 0, 12)
            ));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }
    }
}
