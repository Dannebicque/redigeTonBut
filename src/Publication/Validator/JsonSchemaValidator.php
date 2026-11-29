<?php

declare(strict_types=1);

namespace App\Publication\Validator;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Valide les exports JSON (programme, manifest, catalogue) contre les JSON Schema officiels du module.
 */
final class JsonSchemaValidator
{
    public function __construct(
        #[Autowire('%publication.schema_dir%')]
        private readonly string $schemaDir,
    ) {
    }

    /**
     * @return list<string> Liste des erreurs (vide si valide)
     */
    public function validateJsonString(string $json, string $schemaName): array
    {
        $schemaPath = rtrim($this->schemaDir, '/') . '/' . ltrim($schemaName, '/');
        if (!is_file($schemaPath)) {
            return [sprintf('Schéma JSON introuvable : %s', $schemaPath)];
        }

        try {
            $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [sprintf('JSON invalide : %s', $e->getMessage())];
        }

        $schemaContent = file_get_contents($schemaPath);
        if ($schemaContent === false) {
            return [sprintf('Impossible de lire le schéma JSON : %s', $schemaPath)];
        }

        try {
            $schema = json_decode($schemaContent, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [sprintf('Schéma JSON invalide (%s) : %s', $schemaName, $e->getMessage())];
        }

        $validator = new Validator();
        $validator->validate($data, $schema, Constraint::CHECK_MODE_TYPE_CAST);

        if ($validator->isValid()) {
            return [];
        }

        $errors = [];
        foreach ($validator->getErrors() as $error) {
            $property = $error['property'] !== '' ? $error['property'] : '$';
            $errors[] = sprintf('[%s] %s', $property, $error['message']);
        }

        return $errors;
    }

    public function assertValidJsonString(string $json, string $schemaName): void
    {
        $errors = $this->validateJsonString($json, $schemaName);
        if ($errors !== []) {
            throw new \RuntimeException(sprintf(
                "Échec de validation JSON Schema (%s) :\n- %s",
                $schemaName,
                implode("\n- ", $errors)
            ));
        }
    }
}
