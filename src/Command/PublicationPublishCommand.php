<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationEvent;
use App\Publication\Enum\PublicationStatus;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Publisher\ExportBundleCoordinator;
use App\Publication\Service\PublicationWorkflowManager;
use App\Repository\DepartementRepository;
use App\Repository\Publication\ProgrammePublicationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'orebut:publication:publish',
    description: 'Publie une révision validée et génère le bundle officiel des fichiers + archive ZIP portable.',
)]
final class PublicationPublishCommand extends Command
{
    public function __construct(
        private readonly DepartementRepository $departementRepository,
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly PublicationWorkflowManager $workflowManager,
        private readonly ExportBundleCoordinator $bundleCoordinator,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%publication.export_dir%')]
        private readonly string $defaultExportDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('specialite', 's', InputOption::VALUE_OPTIONAL, 'Sigle ou slug de spécialité')
            ->addOption('annee', null, InputOption::VALUE_OPTIONAL, 'Année de version (2021, 2027...)')
            ->addOption('revision', 'r', InputOption::VALUE_OPTIONAL, 'Numéro de révision à publier')
            ->addOption('export-only', null, InputOption::VALUE_NONE, 'Exporte toutes les publications déjà au statut published sans modifier la base')
            ->addOption('target-dir', null, InputOption::VALUE_OPTIONAL, 'Répertoire cible du bundle décompressé')
            ->addOption('archive-out', null, InputOption::VALUE_OPTIONAL, 'Chemin de l\'archive ZIP globale (par défaut <export_dir>/orebut-publications-bundle.zip)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $exportRoot = rtrim((string) ($input->getOption('target-dir') ?: ($this->defaultExportDir . '/latest')), '/');
        $archiveOut = (string) ($input->getOption('archive-out') ?: (rtrim($this->defaultExportDir, '/') . '/orebut-publications-bundle.zip'));

        $exportOnly = (bool) $input->getOption('export-only');
        $specialite = (string) ($input->getOption('specialite') ?? '');
        $versionAnnee = (int) ($input->getOption('annee') ?? 0);

        if (!$exportOnly) {
            if ($specialite === '' || $versionAnnee <= 0) {
                $io->error('Indiquez --specialite et --annee, ou utilisez --export-only.');

                return Command::INVALID;
            }

            $dept = $this->slugResolver->findDepartement($this->departementRepository, $specialite);
            if ($dept === null) {
                $io->error(sprintf('Spécialité introuvable : %s', $specialite));

                return Command::FAILURE;
            }

            $revOpt = $input->getOption('revision');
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

            $this->workflowManager->publish($publication);
            $io->writeln(sprintf('Publication <info>%s</info> marquée comme publiée en base.', (string) $publication));
        }

        try {
            $report = $this->bundleCoordinator->buildBundle($exportRoot, $archiveOut);

            $this->ensureDatabaseConnectionAlive();

            foreach ($this->publicationRepository->findAllCurrentPublished() as $activePub) {
                $this->entityManager->persist(new PublicationEvent(
                    publication: $activePub,
                    action: 'export_bundle',
                    previousStatus: PublicationStatus::PUBLISHED->value,
                    newStatus: PublicationStatus::PUBLISHED->value,
                    actorUserId: null,
                    actorEmailSnapshot: 'cli',
                    context: [
                        'target_dir' => $exportRoot,
                        'archive_zip' => $archiveOut,
                        'catalogue_sha256' => $report['catalogue_sha256'],
                        'catalogue_schemaorg_sha256' => $report['catalogue_schemaorg_sha256'],
                    ],
                ));
            }
            $this->entityManager->flush();

            $archiveInfo = $report['archive'];
            $io->success(sprintf(
                'Bundle officiel exporté (%d publication(s) active(s)) : dir=%s, zip=%s (%d fichiers, sha256=%s)',
                $report['active_count'],
                $exportRoot,
                $archiveOut,
                $archiveInfo['files_count'] ?? 0,
                substr((string) ($archiveInfo['sha256'] ?? ''), 0, 12)
            ));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $io->error('Échec de génération du bundle officiel : ' . $e->getMessage());

            return Command::FAILURE;
        }
    }

    private function ensureDatabaseConnectionAlive(): void
    {
        $connection = $this->entityManager->getConnection();
        try {
            $connection->executeQuery($connection->getDatabasePlatform()->getDummySelectSQL());
        } catch (\Throwable) {
            $connection->close();
        }
    }
}
