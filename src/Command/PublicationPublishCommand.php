<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Publication\ProgrammePublication;
use App\Entity\Publication\PublicationEvent;
use App\Publication\Enum\PublicationStatus;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Publisher\ArchiveExportPublisher;
use App\Publication\Publisher\LocalAtomicFilesystemPublisher;
use App\Publication\Publisher\StaticBuildCoordinator;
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
use Symfony\Component\Filesystem\Filesystem;

#[AsCommand(
    name: 'orebut:publication:publish',
    description: 'Publie une révision validée, déploie le site statique atomiquement ou effectue un rollback.',
)]
final class PublicationPublishCommand extends Command
{
    public function __construct(
        private readonly DepartementRepository $departementRepository,
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly PublicationWorkflowManager $workflowManager,
        private readonly StaticBuildCoordinator $buildCoordinator,
        private readonly LocalAtomicFilesystemPublisher $atomicPublisher,
        private readonly ArchiveExportPublisher $archivePublisher,
        private readonly EntityManagerInterface $entityManager,
        #[Autowire('%publication.public_dir%')]
        private readonly string $defaultPublicDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('specialite', 's', InputOption::VALUE_OPTIONAL, 'Sigle ou slug de spécialité')
            ->addOption('annee', null, InputOption::VALUE_OPTIONAL, 'Année de version (2021, 2027...)')
            ->addOption('revision', 'r', InputOption::VALUE_OPTIONAL, 'Numéro de révision à publier')
            ->addOption('deploy-only', null, InputOption::VALUE_NONE, 'Déploie toutes les publications déjà au statut published sans modifier la base')
            ->addOption('rollback', null, InputOption::VALUE_NONE, 'Restaure atomiquement la release statique précédente')
            ->addOption('target-dir', null, InputOption::VALUE_OPTIONAL, 'Répertoire cible de déploiement atomique')
            ->addOption('archive-out', null, InputOption::VALUE_OPTIONAL, 'Chemin optionnel d\'une archive ZIP complète du site statique');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $targetDir = (string) ($input->getOption('target-dir') ?: $this->defaultPublicDir);

        if ((bool) $input->getOption('rollback')) {
            try {
                $restored = $this->atomicPublisher->rollback($targetDir);
                $io->success(sprintf('Rollback atomique effectué vers la release "%s" dans %s.', $restored, $targetDir));

                return Command::SUCCESS;
            } catch (\Throwable $e) {
                $io->error($e->getMessage());

                return Command::FAILURE;
            }
        }

        $deployOnly = (bool) $input->getOption('deploy-only');
        $specialite = (string) ($input->getOption('specialite') ?? '');
        $versionAnnee = (int) ($input->getOption('annee') ?? 0);

        if (!$deployOnly) {
            if ($specialite === '' || $versionAnnee <= 0) {
                $io->error('Indiquez --specialite et --annee, ou utilisez --deploy-only / --rollback.');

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

        $stagingDir = null;
        try {
            $buildReport = $this->buildCoordinator->buildToStaging();
            $stagingDir = $buildReport['staging_dir'];

            $deployReport = $this->atomicPublisher->deploy(
                stagingDir: $stagingDir,
                targetRootDir: $targetDir,
                aliasRedirects: $buildReport['alias_redirects'],
            );

            $archiveOut = $input->getOption('archive-out');
            if (is_string($archiveOut) && $archiveOut !== '') {
                $zipReport = $this->archivePublisher->exportZip($deployReport['release_dir'], $archiveOut);
                $io->writeln(sprintf(
                    'Archive portable générée : %s (%d fichiers, sha256=%s)',
                    $zipReport['path'],
                    $zipReport['files_count'],
                    substr($zipReport['sha256'], 0, 12)
                ));
            }

            $this->ensureDatabaseConnectionAlive();

            // Trace l'événement de déploiement sur les publications actives
            foreach ($this->publicationRepository->findAllCurrentPublished() as $activePub) {
                $this->entityManager->persist(new PublicationEvent(
                    publication: $activePub,
                    action: 'deploy',
                    previousStatus: PublicationStatus::PUBLISHED->value,
                    newStatus: PublicationStatus::PUBLISHED->value,
                    actorUserId: null,
                    actorEmailSnapshot: 'cli',
                    context: [
                        'release' => $deployReport['release_name'],
                        'target_dir' => $targetDir,
                        'catalogue_sha256' => $buildReport['catalogue_sha256'],
                    ],
                ));
            }
            $this->entityManager->flush();

            $io->success(sprintf(
                'Site statique déployé atomiquement : release=%s, publications=%d, pages HTML=%d, current=%s',
                $deployReport['release_name'],
                $buildReport['active_count'],
                $buildReport['html_files_count'],
                $deployReport['current_link']
            ));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $io->error('Échec du build ou déploiement (la version en production reste intacte) : ' . $e->getMessage());

            return Command::FAILURE;
        } finally {
            if ($stagingDir !== null && is_dir($stagingDir)) {
                (new Filesystem())->remove($stagingDir);
            }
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
