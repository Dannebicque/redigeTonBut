<?php

declare(strict_types=1);

namespace App\Command;

use App\Publication\Enum\PublicationStatus;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Repository\DepartementRepository;
use App\Repository\Publication\ProgrammePublicationRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'orebut:publication:status',
    description: 'Affiche l\'état des publications et révisions du référentiel ouvert.',
)]
final class PublicationStatusCommand extends Command
{
    public function __construct(
        private readonly DepartementRepository $departementRepository,
        private readonly ProgrammePublicationRepository $publicationRepository,
        private readonly SpecialiteSlugResolver $slugResolver,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('specialite', 's', InputOption::VALUE_OPTIONAL, 'Filtrer par sigle ou slug')
            ->addOption('annee', null, InputOption::VALUE_OPTIONAL, 'Filtrer par année de version')
            ->addOption('status', null, InputOption::VALUE_OPTIONAL, 'Filtrer par statut (generated, validated, published, superseded, withdrawn, error)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $dept = null;
        $specOpt = $input->getOption('specialite');
        if (is_string($specOpt) && $specOpt !== '') {
            $dept = $this->slugResolver->findDepartement($this->departementRepository, $specOpt);
            if ($dept === null) {
                $io->error(sprintf('Spécialité introuvable : %s', $specOpt));

                return Command::FAILURE;
            }
        }

        $versionOpt = $input->getOption('annee');
        $versionAnnee = is_string($versionOpt) && $versionOpt !== '' ? (int) $versionOpt : null;

        $statusOpt = $input->getOption('status');
        $status = null;
        if (is_string($statusOpt) && $statusOpt !== '') {
            $status = PublicationStatus::tryFrom($statusOpt);
            if ($status === null) {
                $io->error(sprintf('Statut inconnu : %s', $statusOpt));

                return Command::INVALID;
            }
        }

        $publications = $this->publicationRepository->findFiltered($dept, $versionAnnee, $status);

        if ($publications === []) {
            $io->info('Aucune publication enregistrée correspondant aux filtres.');

            return Command::SUCCESS;
        }

        $rows = [];
        foreach ($publications as $pub) {
            $rows[] = [
                (string) $pub->getDepartement()->getSigle(),
                $pub->getSpecialiteSlug(),
                (string) $pub->getVersionAnnee(),
                'r' . $pub->getRevision(),
                $pub->getStatus()->value,
                $pub->isCurrentForVersion() ? 'oui' : 'non',
                $pub->getGeneratedAt()->format('Y-m-d H:i'),
                $pub->getPublishedAt()?->format('Y-m-d H:i') ?? '-',
                substr($pub->getSnapshotSha256(), 0, 10),
            ];
        }

        $io->table(
            ['Sigle', 'Slug', 'Version', 'Rev', 'Statut', 'Courante', 'Générée le', 'Publiée le', 'Snapshot'],
            $rows
        );

        return Command::SUCCESS;
    }
}
