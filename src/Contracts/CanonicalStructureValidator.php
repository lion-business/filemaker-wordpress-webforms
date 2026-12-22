<?php

declare(strict_types=1);

namespace FileMakerForms\Contracts;

use InvalidArgumentException;
use Opis\JsonSchema\Validator;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

final class CanonicalStructureValidator
{
    /** @var array<string, int> */
    private const LIMITS = [
        'catalogue' => 1048576,
        'submission' => 262144,
        'result' => 65536
    ];

    // Raw input and structure only ; catalogue semantics to come
    public function validate(string $json, string $expectedContract): stdClass 
    {
        if (!isset(self::LIMITS[$expectedContract])) {
            throw new InvalidArgumentException('Unknown trusted contract selection.');
        }

        $document = (new StrictJsonDecoder())->decode($json, self::LIMITS[$expectedContract]);

        if (!$document instanceof stdClass) {
            throw new ContractViolation('CONTRACT_OBJECT_REQUIRED');
        }

        if (($document->kind ?? null) !== "fm_forms.$expectedContract") {
            throw new ContractViolation('CONTRACT_KIND_MISMATCH', '/kind');
        }

        if (($document->schema_version ?? null) !== 1) {
            throw new ContractViolation('CONTRACT_VERSION_UNSUPPORTED', '/schema_version');
        }

        $schemaPath = dirname(__DIR__, 2).'/contracts/v1/contracts.schema.json';
        $schemaJson = @file_get_contents($schemaPath);

        if ($schemaJson === false) {
            throw new RuntimeException('Bundled contract schema is unavailable.');
        }

        $schema = json_decode($schemaJson, false, 64, JSON_THROW_ON_ERROR);

        if (!$schema instanceof stdClass) {
            throw new RuntimeException('Bundled contract schema is invalid.');
        }

        $schema->{'$id'} = "urn:fm-forms:contracts:1:$expectedContract";
        $schema->{'$ref'} = '#/$defs/'.$expectedContract;

        $validator = new Validator();
        $validator->setMaxErrors(1);
        $validator->setStopAtFirstError(true);

        if (!$validator->validate($document, $schema)->isValid()) {
            throw new ContractViolation('CONTRACT_SCHEMA_INVALID');
        }

        return $document;
    }
}