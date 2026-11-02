<?php

namespace App\Controller;

use App\Classes\Excel\ExcelWriter;
use App\Repository\ApcRessourceRepository;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Route('/ressources-teds', name: 'ressources_teds_')]
class RessourceTedsController extends BaseController
{
    #[Route('/', name: 'index')]
    public function index(ApcRessourceRepository $apcRessourceRepository): Response
    {
        $ressources = $apcRessourceRepository->findRessourceTeds();
        return $this->render('ressource_teds/index.html.twig', [
            'ressources' => $ressources
        ]);
    }

    #[Route('/export', name: 'export')]
    public function export(ApcRessourceRepository $apcRessourceRepository, ExcelWriter $excelWriter): StreamedResponse
    {
        $ressources = $apcRessourceRepository->findRessourceTeds();

        $excelWriter->nouveauFichier('');
        $excelWriter->createSheet('Ressources TEDS');
        $excelWriter->writeCellName('A1', 'Titre');
        $excelWriter->writeCellName('B1', 'Semestre');
        $excelWriter->writeCellName('C1', 'Spécialité');
        $excelWriter->writeCellName('D1', 'Parcours');
        $excelWriter->writeCellName('E1', 'Mots Clés');
        $excelWriter->writeCellName('F1', 'Description');
        $row = 2;
        foreach ($ressources as $ressource) {
            $excelWriter->writeCellName('A' . $row, $ressource->getLibelle());
            $excelWriter->writeCellName('B' . $row, $ressource->getSemestre()?->getLibelle());
            $excelWriter->writeCellName('C' . $row, $ressource->getVersion()?->getDepartement()?->getSigle());
            $excelWriter->writeCellName('D' . $row, $ressource->getSemestre()?->getApcParcours()?->getLibelle());
            $excelWriter->writeCellName('E' . $row, $ressource->getMotsCles());
            $excelWriter->writeCellName('F' . $row, $ressource->getDescription());
            $row++;
        }

        return $excelWriter->genereFichier('ressources_teds.xlsx');
    }
}
