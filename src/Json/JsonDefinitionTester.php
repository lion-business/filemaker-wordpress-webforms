<?php
declare(strict_types=1);

namespace FileMakerForms\Json;

use Closure;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

final class JsonDefinitionTester
{
    /** @var Closure(string): stdClass */
    private readonly Closure $validator;

    /** @param null|Closure(string): stdClass $validator */
    public function __construct(?Closure $validator = null)
    {
        $this->validator = $validator ?? static fn(string $json): stdClass => (new CanonicalCatalogueValidator())->validate($json, true);
    }

    /**
     * @return array{
     *     valid: bool,
     *     forms: int,
     *     fields: int,
     *     error: null|array{code: string, path: string, offset: ?int}
     * }
     */
    public function validate(string $json): array
    {
        try {
            if (strlen($json) > StrictJsonDecoder::MAX_BYTES) {
                throw new ContractViolation('JSON_TOO_LARGE');
            }

            $catalogue = ($this->validator)($json);
            $fields = 0;

            foreach ($catalogue->forms as $form) {
                $fields += count($form->fields);
            }

            return ['valid' => true, 'forms' => count($catalogue->forms), 'fields' => $fields, 'error' => null];
        } catch (ContractViolation $e) {
            return ['valid' => false, 'forms' => 0, 'fields' => 0, 'error' => $e->details()];
        } catch (Throwable) {
            return [
                'valid' => false,
                'forms' => 0,
                'fields' => 0,
                'error' => [
                    'code' => 'VALIDATOR_UNAVAILABLE',
                    'path' => '',
                    'offset' => null
                ]
            ];
        }
    }

    public function example(): string
    {
        return json_encode((object) [
            'kind' => 'fm_forms.catalogue',
            'schema_version' => 1,
            'forms' => [(object) [
                'key' => 'contact',
                'revision' => 1,
                'default_locale' => 'en_US',
                'name' => (object) ['en_US' => 'Contact'],
                'fields' => [(object) [
                    'key' => 'email',
                    'type' => 'email',
                    'label' => (object) ['en_US' => 'Email'],
                    'required' => true
                ]]
            ]]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}