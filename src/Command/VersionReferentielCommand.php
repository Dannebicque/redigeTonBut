<?php

namespace App\Command;

//ALTER TABLE apc_competence ADD numero_identifiant INT NOT NULL;
use App\Classes\Export\DepartementExport;
use App\Repository\VersionRepository;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;

#[AsCommand(
    name: 'app:version:referentiel',
    description: 'Genere le fichier de version de la partie référentiel de formation',
)]
class VersionReferentielCommand extends Command
{
    private const DEFAULT_ANNEE = 2027;

    private string $projectDir;

    public function __construct(
        protected DepartementExport $departementExport,
        protected VersionRepository $versionRepository,
        KernelInterface $kernel,
    )
    {
        $this->projectDir = $kernel->getProjectDir();
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'annee',
            InputArgument::OPTIONAL,
            'Année/version pour laquelle générer les fichiers',
            self::DEFAULT_ANNEE
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $annee = (int) $input->getArgument('annee');
        $baseDir = $this->projectDir . '/public/version-referentiel/' . $annee . '/';

        $versions = $this->versionRepository->findByVersion($annee);
        foreach ($versions as $version) {
            $specialite = $version->getDepartement();
            $io->note(sprintf('Génération pour la spécialité %s', $specialite->getLibelle()));
            $tabJson = $this->departementExport->genereJsonReferentiel($version);
            $name = 'but-referentiel-' . $specialite->getSigle().
                '-' . $specialite->getNumeroAnnexe().'-'.$annee;

            $filePath = $baseDir . $specialite->getNumeroAnnexe() . '/' . $name . '.json';
            if (!is_dir($baseDir . $specialite->getNumeroAnnexe())) {
                if (!mkdir($concurrentDirectory = $baseDir . $specialite->getNumeroAnnexe(), 0777, true) && !is_dir($concurrentDirectory)) {
                    throw new RuntimeException(sprintf('Directory "%s" was not created', $concurrentDirectory));
                }
            }

            file_put_contents($filePath, json_encode($tabJson));
            $io->success(sprintf('Fichier %s généré pour la spécialité %s.', $name, $specialite->getLibelle()));
        }

        $io->success('Fichiers générés avec succès.');

        return Command::SUCCESS;
    }
}
