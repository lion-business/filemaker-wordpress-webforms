<?php

declare(strict_types=1);

use Opis\JsonSchema\Validator;

beforeEach(function(): void {
    $root = dirname(__DIR__, 2);

    $this->schemaJson = file_get_contents($root.'/contracts/v1/contracts.schema.json');
    $this->examplesJson = file_get_contents($root.'/tests/Fixtures/Contracts/examples.json');

    expect($this->schemaJson)->toBeString();
    expect($this->examplesJson)->toBeString();

    $this->examples = json_decode($this->examplesJson, false, 64, JSON_THROW_ON_ERROR);
    
    $this->validateContract = function(string $contract, mixed $document): bool {
        $schema = json_decode($this->schemaJson, false, 64, JSON_THROW_ON_ERROR);
        $schema->{'$id'} .= ':'.$contract;
        $schema->{'$ref'} = '#/$defs/'.$contract;

        return (new Validator())->validate($document, $schema)->isValid();
    };
});

it('accepts the documented canonical example', function(string $contract, string $example): void {
    expect(($this->validateContract)($contract, $this->examples->{$example}))->toBeTrue();
})->with([
    'minimal catalogue' => ['catalogue', 'catalogue'],
    'multiple localized forms' => ['catalogue', 'multiform_catalogue'],
    'submission' => ['submission', 'submission'],
    'local acceptance' => ['result', 'accepted'],
    'validation rejection' => ['result', 'rejected'],
    'known error' => ['result', 'error'],
    'unknown delivery outcome' => ['result', 'unknown']
]);

it('rejects structurally invalid canonical documents', function(string $contract, string $example, Closure $change): void {
    $document = $this->examples->{$example};
    $change($document);

    expect(($this->validateContract)($contract, $document))->toBeFalse();
})->with([
    'unknown schema version' => ['catalogue', 'catalogue', function($d) { $d->schema_version = 2; }],
    'string schema version' => ['catalogue', 'catalogue', function($d) { $d->schema_version = '1'; }],
    'credentials in catalogue' => ['catalogue', 'catalogue', function($d) { $d->password = 'not-a-secret'; }],
    'destination in form' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->destination = 'other'; }],
    'legacy envelope' => ['catalogue', 'catalogue', function($d) { unset($d->kind); }],
    'reserved field key' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->fields[0]->key = 'action'; }],
    'metadata field prefix' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->fields[0]->key = 'fm_form_id'; }],
    'numeric field key' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->fields[0]->key = '399'; }],
    'PHP array name' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->fields[0]->key = 'email[]'; }],
    'string boolean' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->fields[0]->required = 'false'; }],
    'unlocalized label' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->fields[0]->label = 'Email'; }],
    'unsupported upload' => ['catalogue', 'catalogue', function($d) { $d->forms[0]->fields[0]->type = 'file'; }],
    'invalid number default' => ['catalogue', 'multiform_catalogue', function($d) { $d->forms[1]->fields[1]->default = '1'; }],
    'imprecise currency default' => ['catalogue', 'multiform_catalogue', function($d) { $d->forms[1]->fields[0]->default = 0.1; }],
    'choice without options' => ['catalogue', 'multiform_catalogue', function($d) { unset($d->forms[0]->fields[0]->options); }],
    'scalar checkbox default' => ['catalogue', 'multiform_catalogue', function($d) { $d->forms[0]->fields[1]->default = 'news'; }],
    'repeated checkbox default' => ['catalogue', 'multiform_catalogue', function ($d) { $d->forms[0]->fields[1]->default = ['news', 'news']; }],
    'hidden field without default' => ['catalogue', 'multiform_catalogue', function ($d) { unset($d->forms[0]->fields[2]->default); }],
    'password default' => ['catalogue', 'catalogue', function ($d) { $d->forms[0]->fields[0]->type = 'password'; $d->forms[0]->fields[0]->default = 'unsafe'; }],
    'nonpositive step' => ['catalogue', 'multiform_catalogue', function ($d) { $d->forms[1]->fields[1]->validation->step = 0; }],
    'array instead of values object' => ['submission', 'submission', function ($d) { $d->values = []; }],
    'visitor-supplied target' => ['submission', 'submission', function ($d) { $d->layout = 'Unauthorized'; }],
    'invalid request identity' => ['submission', 'submission', function ($d) { $d->request_id = 'render-instance'; }],
    'acceptance without confirmation' => ['result', 'accepted', function ($d) { $d->confirmation = 'none'; }],
    'technical error called acceptance' => ['result', 'error', function ($d) { $d->status = 'accepted'; }],
    'business rejection called unknown' => ['result', 'rejected', function ($d) { $d->status = 'unknown'; }],
    'raw remote message' => ['result', 'error', function ($d) { $d->message = 'internal server details'; }]
]);

it('requires the expected contract rather than trusting the document kind', function(): void {
    expect(($this->validateContract)('catalogue', $this->examples->submission))->toBeFalse();
    expect(($this->validateContract)('submission', $this->examples->accepted))->toBeFalse();
});