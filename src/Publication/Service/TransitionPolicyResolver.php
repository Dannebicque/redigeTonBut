<?php

declare(strict_types=1);

namespace App\Publication\Service;

use App\Entity\Publication\PublicationTransitionPolicy;
use App\Repository\Publication\PublicationTransitionPolicyRepository;

/**
 * Résout la matrice nationale de transition 2021 / 2027 par rentrée universitaire et niveau (BUT1..BUT3).
 */
final class TransitionPolicyResolver
{
    /**
     * Matrice de repli si la table `publication_transition_policy` est vide (tests unitaires sans fixtures).
     *
     * @var list<array{academic_year: int, but1: int, but2: int, but3: int}>
     */
    private const array DEFAULT_MATRIX = [
        ['academic_year' => 2026, 'but1' => 2021, 'but2' => 2021, 'but3' => 2021],
        ['academic_year' => 2027, 'but1' => 2027, 'but2' => 2021, 'but3' => 2021],
        ['academic_year' => 2028, 'but1' => 2027, 'but2' => 2027, 'but3' => 2021],
        ['academic_year' => 2029, 'but1' => 2027, 'but2' => 2027, 'but3' => 2027],
    ];

    public function __construct(
        private readonly ?PublicationTransitionPolicyRepository $repository = null,
    ) {
    }

    /**
     * @return list<array{academic_year: int, but1: int, but2: int, but3: int}>
     */
    public function getMatrix(): array
    {
        if ($this->repository === null) {
            return self::DEFAULT_MATRIX;
        }

        $rows = $this->repository->findActiveOrdered();
        if ($rows === []) {
            return self::DEFAULT_MATRIX;
        }

        $grouped = [];
        foreach ($rows as $row) {
            if (!$row instanceof PublicationTransitionPolicy) {
                continue;
            }
            $year = $row->getAcademicYear();
            if (!isset($grouped[$year])) {
                $grouped[$year] = [
                    'academic_year' => $year,
                    'but1' => 2021,
                    'but2' => 2021,
                    'but3' => 2021,
                ];
            }

            $butKey = 'but' . $row->getButYear();
            if (in_array($butKey, ['but1', 'but2', 'but3'], true)) {
                $grouped[$year][$butKey] = $row->getTargetVersionAnnee();
            }
        }

        ksort($grouped);

        return array_values($grouped);
    }

    /**
     * @return array{
     *     first_academic_year: int,
     *     last_academic_year: ?int,
     *     regles_transitoires: list<array{rentree: int, but1: int, but2: int, but3: int}>,
     *     description: string
     * }
     */
    public function resolveForVersion(int $versionAnnee): array
    {
        $matrix = $this->getMatrix();
        $regles = [];
        $yearsUsingVersion = [];

        foreach ($matrix as $row) {
            $regles[] = [
                'rentree' => $row['academic_year'],
                'but1' => $row['but1'],
                'but2' => $row['but2'],
                'but3' => $row['but3'],
            ];

            if ($row['but1'] === $versionAnnee || $row['but2'] === $versionAnnee || $row['but3'] === $versionAnnee) {
                $yearsUsingVersion[] = $row['academic_year'];
            }
        }

        $lastYear = null;
        if ($versionAnnee < 2027) {
            $lastRow = $matrix[array_key_last($matrix)] ?? null;
            if ($lastRow !== null && $lastRow['but1'] !== $versionAnnee && $lastRow['but2'] !== $versionAnnee && $lastRow['but3'] !== $versionAnnee) {
                $lastYear = $yearsUsingVersion !== [] ? max($yearsUsingVersion) : 2028;
            }
        }

        $description = $versionAnnee >= 2027
            ? 'Déploiement progressif du programme national 2027 par cohorte : BUT1 en 2027, BUT2 en 2028, BUT3 en 2029.'
            : 'Programme national 2021 maintenu en extinction progressive pour les cohortes entrées avant septembre 2027 (dernière rentrée BUT3 en 2028).';

        return [
            'first_academic_year' => $versionAnnee,
            'last_academic_year' => $lastYear,
            'regles_transitoires' => $regles,
            'description' => $description,
        ];
    }
}
