<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\Version;
use App\Publication\Normalizer\SpecialiteSlugResolver;
use App\Publication\Service\PublicationWorkflowManager;
use App\Repository\DepartementRepository;
use App\Repository\VersionRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'orebut:publication:generate',
    description: 'Génère un snapshot immuable et les artefacts de publication pour une ou plusieurs versions de programme national.',
)]
final class PublicationGenerateCommand extends Command
{
    public function __construct(
        private readonly DepartementRepository $departementRepository,
        private readonly VersionRepository $versionRepository,
        private readonly SpecialiteSlugResolver $slugResolver,
        private readonly PublicationWorkflowManager $workflowManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('specialite', 's', InputOption::VALUE_OPTIONAL, 'Sigle ou slug de spécialité (ex. MMI, MLT, glt, info-com)')
            ->addOption('annee', null, InputOption::VALUE_OPTIONAL, 'Année de version du programme (ex. 2021, 2027)')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Générer pour toutes les spécialités (filtrable par --annee)')
            ->addOption('format', 'f', InputOption::VALUE_OPTIONAL | InputOption::VALUE_IS_ARRAY, 'Formats souhaités (json, schemaorg, markdown, pdf)', [])
            ->addOption('reference', null, InputOption::VALUE_OPTIONAL, 'Référence réglementaire')
            ->addOption('source-url', null, InputOption::VALUE_OPTIONAL, 'URL de la source officielle')
            ->addOption('output-dir', 'o', InputOption::VALUE_OPTIONAL, 'Répertoire cible personnalisé (utile avec --dry-run)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Valide et génère sans aucune écriture en base de données');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $specialiteArg = $input->getOption('specialite');
        $versionOpt = $input->getOption('annee');
        $all = (bool) $input->getOption('all');
        /** @var list<string> $formats */
        $formats = (array) $input->getOption('format');
        $dryRun = (bool) $input->getOption('dry-run');
        $outputDir = $input->getOption('output-dir');
        $reference = $input->getOption('reference');
        $sourceUrl = $input->getOption('source-url');

        if (!$all && !is_string($specialiteArg)) {
            $io->error('Indiquez --specialite=<sigle|slug> ou --all.');

            return Command::INVALID;
        }

        $versionAnnee = is_string($versionOpt) && $versionOpt !== '' ? (int) $versionOpt : null;

        /** @var list<Version> $versions */
        $versions = [];
        if ($all) {
            $allDepts = $this->departementRepository->findAll();
            foreach ($allDepts as $dept) {
                if ($versionAnnee !== null) {
                    $v = $this->versionRepository->findOneByAnneeAndDepartement($dept, $versionAnnee);
                    if ($v instanceof Version) {
                        $versions[] = $v;
                    }
                } else {
                    foreach ($dept->getVersions() as $v) {
                        $versions[] = $v;
                    }
                }
            }
        } else {
            $dept = $this->slugResolver->findDepartement($this->departementRepository, (string) $specialiteArg);
            if ($dept === null) {
                $io->error(sprintf('Spécialité introuvable : %s', (string) $specialiteArg));

                return Command::FAILURE;
            }

            if ($versionAnnee !== null) {
                $v = $this->versionRepository->findOneByAnneeAndDepartement($dept, $versionAnnee);
                if (!$v instanceof Version) {
                    $io->error(sprintf('Aucune version %d trouvée pour %s.', $versionAnnee, (string) $dept->getSigle()));

                    return Command::FAILURE;
                }
                $versions[] = $v;
            } else {
                foreach ($dept->getVersions() as $v) {
                    $versions[] = $v;
                }
            }
        }

        if ($versions === []) {
            $io->warning('Aucune version correspondant aux critères.');

            return Command::FAILURE;
        }

        $io->title(sprintf(
            'Génération de %d version(s)%s',
            count($versions),
            $dryRun ? ' [DRY-RUN]' : ''
        ));

        $failures = 0;
        foreach ($versions as $version) {
            $sigle = (string) $version->getDepartement()?->getSigle();
            $annee = (int) $version->getAnnee();
            try {
                $pub = $this->workflowManager->generate(
                    version: $version,
                    formats: $formats,
                    actor: null,
                    regulatoryReference: is_string($reference) ? $reference : null,
                    officialSourceUrl: is_string($sourceUrl) ? $sourceUrl : null,
                    dryRun: $dryRun,
                    customOutputDir: is_string($outputDir) ? $outputDir : null,
                );

                $io->writeln(sprintf(
                    ' <info>[OK]</info> %s %d (slug=%s, rev=r%d, sha256=%s, fichiers=%d)',
                    $sigle,
                    $annee,
                    $pub->getSpecialiteSlug(),
                    $pub->getRevision(),
                    substr($pub->getSnapshotSha256(), 0, 12),
                    count($pub->getFilesChecksums())
                ));
            } catch (\Throwable $e) {
                ++$failures;
                $io->writeln(sprintf(' <error>[ERR]</error> %s %d : %s', $sigle, $annee, $e->getMessage()));
            }
        }

        if ($failures > 0) {
            $io->error(sprintf('%d génération(s) en erreur.', $failures));

            return Command::FAILURE;
        }

        $io->success('Génération terminée avec succès.');

        return Command::SUCCESS;
    }
}
