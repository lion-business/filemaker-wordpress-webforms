<?php

declare(strict_types=1);

use FileMakerForms\Admin\ConnectionsPage;
use FileMakerForms\Admin\JsonTesterPage;
use FileMakerForms\Admin\LocalFormsPage;
use FileMakerForms\Admin\LocalInboxPage;
use FileMakerForms\Admin\ManualImportPage;
use FileMakerForms\Admin\SettingsNavigation;
use FileMakerForms\Catalogue\CanonicalDefinitionJson;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueSchema;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Catalogue\ManualCatalogueWorkflow;
use FileMakerForms\Catalogue\ManualImportReviewToken;
use FileMakerForms\Catalogue\ScriptImportWorkflow;
use FileMakerForms\Catalogue\ScriptSourceAdminWorkflow;
use FileMakerForms\Catalogue\ScriptSourceDefinition;
use FileMakerForms\Catalogue\SourceCatalogueImporter;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Connections\ConnectionAdminWorkflow;
use FileMakerForms\Connections\ConnectionNetworkPolicy;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Connections\DataApiConnectionProbe;
use FileMakerForms\Connections\DataApiSession;
use FileMakerForms\Connections\DataApiTransport;
use FileMakerForms\Contracts\CanonicalCatalogueValidator;
use FileMakerForms\Forms\Form;
use FileMakerForms\Forms\SubmissionRateLimitPolicy;
use FileMakerForms\Forms\Validators\SubmissionSignatureValidator;
use FileMakerForms\Forms\Validators\SubmissionValueValidator;
use FileMakerForms\Presentation\CanonicalFieldRenderer;
use FileMakerForms\Presentation\CanonicalPublicBlocks;
use FileMakerForms\Presentation\SavedPlacementIndex;
use FileMakerForms\Presentation\WordPressSavedPlacementReader;
use FileMakerForms\Submission\DataApiFormTargetStore;
use FileMakerForms\Submission\LocalInboxEntry;
use FileMakerForms\Submission\LocalInboxPolicy;
use FileMakerForms\Submission\LocalSubmissionEndpoints;
use FileMakerForms\Submission\ParsedSubmission;
use FileMakerForms\Submission\PublicSubmissionParser;
use FileMakerForms\Submission\SubmissionAdmissionStore;
use FileMakerForms\Submission\SubmissionAttempt;
use FileMakerForms\Submission\SubmissionContext;
use FileMakerForms\Submission\SubmissionContextToken;
use FileMakerForms\Submission\SubmissionDeliveryCoordinator;
use FileMakerForms\Submission\SubmissionDeployment;
use FileMakerForms\Submission\SubmissionHttpResponse;
use FileMakerForms\Submission\SubmissionRatePolicy;
use FileMakerForms\Submission\SubmissionRequestHandler;
use FileMakerForms\Submission\SubmissionTables;
use FileMakerForms\Submission\WordPressSubmissionAccess;
use FileMakerForms\Sync\Contracts\FormCatalogSourceContract;
use FileMakerForms\Sync\Contracts\FormStoreContract;

if (getenv('FM_FORMS_ALLOW_DB_TESTS') === '1') {
    require_once __DIR__.'/Integration/bootstrap.php';
}

if (!defined('ABSPATH')) {
    $testWordPressRoot = getenv('FM_FORMS_TEST_WP_ROOT');
    $databaseTests = getenv('FM_FORMS_ALLOW_DB_TESTS') === '1' && is_string($testWordPressRoot) && $testWordPressRoot !== '';

    define('ABSPATH', $databaseTests ? rtrim($testWordPressRoot, '/').'/' : dirname(__DIR__).'/');
}

require_once __DIR__.'/Support/RecordingSubmissionDestination.php';
require_once __DIR__.'/Support/TestCanonicalCatalogueStore.php';
require_once __DIR__.'/Support/StaticSubmissionDeploymentResolver.php';
require_once __DIR__.'/Support/ManualImportTestRedirect.php';
require_once __DIR__.'/Support/InboxTestRedirect.php';
require_once __DIR__.'/Support/ConnectionsTestRedirect.php';
require_once __DIR__.'/Support/RecordingDataApiExecutor.php';
require_once __DIR__.'/Support/QueuedDataApiExecutor.php';
require_once __DIR__.'/Support/RecordingOdbcPdo.php';

if (getenv('FM_FORMS_ALLOW_DB_TESTS') !== '1') {
    if (!function_exists('__')) {
        function __(string $text, string $domain = 'default'): string {
            return $text;
        }
    }
    
    if (!function_exists('absint')) {
        function absint(mixed $value): int {
            return abs((int) $value);
        }
    }
    
    if (!function_exists('sanitize_text_field')) {
        function sanitize_text_field(mixed $value): string {
            if (!is_scalar($value)) {
                return '';
            }
    
            $value = strip_tags((string) $value);
            $value = preg_replace('/[\r\n\t ]+/', ' ', $value);
    
            return trim(is_string($value) ? $value : '');
        }
    }
    
    if (!function_exists('sanitize_key')) {
        function sanitize_key(mixed $value): string {
            $value = strtolower((string) $value);
    
            return preg_replace('/[^a-z0-9_\-]/', '', $value) ?? '';
        }
    }
    
    if (!function_exists('sanitize_textarea_field')) {
        function sanitize_textarea_field(mixed $value): string {
            if (!is_scalar($value)) {
                return '';
            }
    
            return trim(strip_tags((string) $value));
        }
    }
    
    if (!function_exists('wp_json_encode')) {
        function wp_json_encode(mixed $value, int $flags = 0, int $depth = 512): string|false {
            return json_encode($value, $flags, $depth);
        }
    }
    
    if (!function_exists('apply_filters')) {
        function apply_filters(string $hookName, mixed $value, mixed ...$args): mixed {
            return $value;
        }
    }
}

if (!function_exists('wp_unslash')) {
    function wp_unslash($value) {
        return is_array($value) ? array_map('wp_unslash', $value) : stripslashes((string) $value);
    }
}

function makeMultiplicityTestForm(): Form
{
    return new Form(
        id: 1,
        filemakerId: 76,
        key: 'test',
        name: 'Test form',
        version: 1,
        schemaVersion: 1,
        schema: [
            'inputs' => [
                [
                    'key' => '399',
                    'type' => 'email',
                    'label' => 'Email',
                ],
                [
                    'key' => '401',
                    'type' => 'radio',
                    'label' => 'Choice',
                ],
                [
                    'key' => '500',
                    'type' => 'checkbox',
                    'label' => 'Options',
                ],
                [
                    'key' => '600',
                    'type' => 'hidden',
                    'label' => 'Hidden',
                ],
            ],
        ],
        syncedAt: '2026-09-15 10:00:00'
    );
}

function validCatalogForm(int $id, string $key): array {
    return ['filemaker_id' => $id, 'form_key' => $key];
}

function makeFormStore(?int $failOnFileMakerId = null): FormStoreContract {
    return new class($failOnFileMakerId) implements FormStoreContract {
        public array $events = [];
        public array $forms = [];
        public array $deletedExcept = [];

        public function __construct(private ?int $failOnFileMakerId) 
        {}

        public function beginTransaction(): void
        {
            $this->events[] = 'begin';
        }

        public function upsert(array $form): string
        {
            $id = (int) $form['filemaker_id'];
            $this->events[] = "upsert:$id";

            if ($this->failOnFileMakerId === $id) {
                throw new RuntimeException('Simulated database failure.');
            }

            $this->forms[$id] = $form;

            return 'added';
        }

        public function deleteExceptFileMakerIds(array $fileMakerIds): int 
        {
            $this->events[] = 'delete-stale';
            $this->deletedExcept = $fileMakerIds;

            return 0;
        }

        public function commitTransaction(): void
        {
            $this->events[] = 'commit';
        }

        public function rollbackTransaction(): void
        {
            $this->events[] = 'rollback';
        }
    };
}

function makeSignatureTestForm(): Form
{
    return new Form(
        id: 12,
        filemakerId: 76,
        key: 'Analyse de budget',
        name: '100000 ADBG',
        version: 1,
        schemaVersion: 1,
        schema: [
            'inputs' => [
                [
                    'key' => '398',
                    'type' => 'text',
                ],
                [
                    'key' => '399',
                    'type' => 'email',
                ],
                [
                    'key' => '401',
                    'type' => 'radio',
                ],
            ],
        ],
        syncedAt: '2026-09-15 10:00:00'
    );
}

function signatureValidator(): SubmissionSignatureValidator
{
    return new SubmissionSignatureValidator('test-secret');
}

function choiceInput(): array
{
    return [
        'options' => [
            [
                'label' => 'Oui',
                'value' => 'Oui'
            ],
            [
                'label' => 'Non',
                'value' => 'Non'
            ]
        ]
    ];
}

function valueValidator(): SubmissionValueValidator
{
    return new SubmissionValueValidator();
}

function rawSynchronizedForm(int $id, string $key, string $name): array {
    return [
        'filemaker_id' => $id,
        'form_key' => $key,
        'name' => $name,
        'version' => 1,
        'schema_version' => 1,
        'inputs' => [
            [
                'id' => 399,
                'key' => 399,
                'label' => 'Email',
                'type' => 'email',
                'required' => true,
                'placeholder' => null,
                'default' => null,
            ]
        ]
    ];
}

function fakeCatalogSource(array $response): FormCatalogSourceContract {
    return new class($response) implements FormCatalogSourceContract {

        public function __construct(private array $response) 
        {}

        public function fetch(): array
        {
            return $this->response;
        }
    };
}

function recordingFormStore(): FormStoreContract
{
    return new class implements FormStoreContract {
        public array $events = [];
        public array $savedForms = [];
        public array $keptIds = [];
        public function beginTransaction(): void
        {
            $this->events[] =
                'begin';
        }

        public function upsert(array $form): string
        {
            $this->events[] = 'upsert';
            $this->savedForms[] = $form;

            return 'added';
        }

        public function deleteExceptFileMakerIds(array $fileMakerIds): int 
        {
            $this->events[] = 'delete-stale';
            $this->keptIds = $fileMakerIds;

            return 0;
        }

        public function commitTransaction(): void
        {
            $this->events[] = 'commit';
        }

        public function rollbackTransaction(): void
        {
            $this->events[] = 'rollback';
        }
    };
}

function rateLimitPolicy(): SubmissionRateLimitPolicy
{
    return new SubmissionRateLimitPolicy('test-secret');
}

function semanticTestCatalogue(): stdClass
{
    $path = __DIR__.'/Fixtures/Contracts/examples.json';
    $json = file_get_contents($path);

    if ($json === false) {
        throw new RuntimeException('Cannot read the canonical contract examples fixture.');
    }

    return json_decode($json, false, 64, JSON_THROW_ON_ERROR)->catalogue;
}

function semanticTestField(array $properties): stdClass
{
    return json_decode(json_encode(array_replace([
        'key' => 'value',
        'type' => 'text',
        'label' => ['en_US' => 'Value'],
    ], $properties), JSON_THROW_ON_ERROR ), false, 64, JSON_THROW_ON_ERROR);
}

function semanticTestJson(stdClass $document): string
{
    return json_encode($document, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
}

function sourceImportDefinition(string $key = 'contact', int $revision = 1, string $name = 'Contact'): stdClass {
    return (object) [
        'key' => $key,
        'revision' => $revision,
        'default_locale' => 'en_US',
        'name' => (object) ['en_US' => $name],
        'fields' => [
            (object) [
                'key' => 'email',
                'type' => 'email',
                'label' => (object) ['en_US' => 'Email'],
                'required' => true
            ]
        ]
    ];
}

/** @param list<stdClass> $forms */
function sourceImportJson(array $forms): string
{
    return json_encode((object) ['kind' => 'fm_forms.catalogue', 'schema_version' => 1, 'forms' => $forms], JSON_THROW_ON_ERROR);
}

function sourceImportRecord(string $id, string $sourceId, stdClass $definition, string $state = 'draft', bool $present = true): CanonicalFormRecord {
    $validated = (new CanonicalCatalogueValidator())->validate(sourceImportJson([$definition]));
    $form = $validated->forms[0];

    return new CanonicalFormRecord($id, $sourceId, $form->key, $form->revision, CanonicalDefinitionJson::encode($form), $state, $present);
}

function sourceTestImporter(TestCanonicalCatalogueStore $store): SourceCatalogueImporter {
    $sequence = 0;

    return new SourceCatalogueImporter($store, static function() use(&$sequence): string {
        return sprintf('f0000000-0000-4000-8000-%012d', ++$sequence);
    });
}

function legacyTestRows(): array {
    $form = (object) [
        'filemaker_id' => 76,
        'form_key' => '100000 ADBG',
        'name' => 'Budget',
        'version' => 1,
        'schema_version' => 1,
        'introduction' => '',
        'inputs' => [
            (object) [
                'key' => '399',
                'type' => 'email',
                'label' => 'Email',
                'required' => true,
                'placeholder' => null,
                'default' => null
            ]
        ]
    ];

    return [[
        'id' => '42',
        'filemaker_id' => '76',
        'form_key' => $form->form_key,
        'version' => '1',
        'schema_json' => json_encode($form, JSON_THROW_ON_ERROR)
    ]];
}

function changeLegacyField(array $properties): array {
    $rows = legacyTestRows();
    $form = json_decode($rows[0]['schema_json'], false, 64, JSON_THROW_ON_ERROR);

    foreach ($properties as $key => $value) {
        $form->inputs[0]->{$key} = $value;
    }

    $rows[0]['schema_json'] = json_encode($form, JSON_THROW_ON_ERROR);

    return $rows;
}

function submissionTestDocument(stdClass $values): stdClass {
    return (object) [
        'action' => 'filemaker_form_submit_v2',
        'fm_request_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'fm_context' => 'render-token',
        '_wpnonce' => 'nonce-token',
        'fm_honeypot' => '',
        'values' => $values
    ];
}

function submissionFormBody(array $pairs = []): string {
    $metadata = get_object_vars(submissionTestDocument(new stdClass()));
    unset($metadata['values']);

    $parts = [];

    foreach ($metadata as $key => $value) {
        $parts[] = rawurlencode($key).'='.rawurlencode($value);
    }

    return implode('&', [...$parts, ...$pairs]);
}

function submissionTestDefinition(array $fields): stdClass {
    $form = sourceImportDefinition('submission');
    $form->fields = array_map(semanticTestField(...), $fields);

    return (new CanonicalCatalogueValidator())->validate(sourceImportJson([$form]))->forms[0];
}

function parsedSubmissionValues(stdClass $values): ParsedSubmission {
    return (new PublicSubmissionParser())->parse(json_encode(submissionTestDocument($values), JSON_THROW_ON_ERROR), 'application/json');
}

function contextTestForm(array $changes = []): CanonicalFormRecord {
    return new CanonicalFormRecord(...array_replace([
        'id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'sourceId' => 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb',
        'key' => 'submission',
        'revision' => 1,
        'definitionJson' => json_encode(submissionTestDefinition([['key' => 'email', 'type' => 'email', 'required' => true]]), JSON_THROW_ON_ERROR),
        'state' => 'active',
        'present' => true
    ], $changes));
}

function contextTestPlacement(?CanonicalFormRecord $form = null, array $changes = []): SubmissionContext {
    return new SubmissionContext(...array_replace([
        'siteId' => 1,
        'form' => $form ?? contextTestForm(),
        'placementId' => 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
        'pageId' => 42,
        'placementRevision' => 1,
        'deployedKeys' => ['email']
    ], $changes));
}

function contextTestRequest(SubmissionContextToken $tokens, SubmissionContext $context, string $scope, int $now): ParsedSubmission {
    $document = submissionTestDocument((object) ['email' => 'person@example.com']);
    $document->fm_context = $tokens->issue($context, $scope, $now);

    return (new PublicSubmissionParser())->parse(json_encode($document, JSON_THROW_ON_ERROR), 'application/json');
}

function contextTestSignedPayload(array $payload): string {
    $encoded = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
    $message = 'r1.'.$encoded;
    $key = hash_hmac('sha256', 'filemaker-forms:render-context:v1', str_repeat('k', 32), true);

    return $message.'.'.hash_hmac('sha256', $message, $key);
}

function wordpressAccessPost(array $changes = []): int {
    $id = wp_insert_post(array_replace([
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => 'FM access test '.bin2hex(random_bytes(8)),
        'post_content' => ''
    ], $changes), true);

    if (is_wp_error($id) || $id < 1) {
        throw new RuntimeException('TEST_POST_CREATE_FAILED');
    }

    $GLOBALS['fm_access_test_posts'][] = $id;

    return $id;
}

function wordpressAccessUser(string $role): int {
    $name = 'fm_access_'.bin2hex(random_bytes(8));

    $id = wp_insert_user([
        'user_login' => $name,
        'user_pass' => bin2hex(random_bytes(32)),
        'user_email' => $name.'@example.invalid',
        'role' => $role
    ]);

    if (is_wp_error($id)) {
        throw new RuntimeException('TEST_USER_CREATE_FAILED');
    }

    $GLOBALS['fm_access_test_users'][] = $id;

    return $id;
}

function wordpressAccessLogin(int $userId): void {
    $expires = time() + 3600;
    $session = WP_Session_Tokens::get_instance($userId)->create($expires);
    $_COOKIE[LOGGED_IN_COOKIE] = wp_generate_auth_cookie($userId, $expires, 'logged_in', $session);

    wp_set_current_user($userId);
}

function wordpressAccessRequest(WordPressSubmissionAccess $access, CanonicalFormRecord $form, SubmissionContext $placement, string $cookie, int $now): ParsedSubmission {
    $render = $access->renderContext($form, $placement, $cookie, $now);
    $document = submissionTestDocument((object) ['email' => 'person@example.com']);

    $document->fm_context = $render['context'];
    $document->_wpnonce = $render['nonce'];

    return (new PublicSubmissionParser())->parse(json_encode($document, JSON_THROW_ON_ERROR), 'application/json');
}

function admissionTestAttempt(array $changes = []): SubmissionAttempt {
    return new SubmissionAttempt(...array_replace([
        'context' => contextTestPlacement(),
        'requestId' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee',
        'visitorScope' => str_repeat('s', 64),
        'values' => (object) ['email' => 'private@example.com'],
        'destinationId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
        'destinationRevision' => 1,
        'secret' => str_repeat('k', 32)
    ], $changes));
}

function admissionTestStore(CatalogueConnection $db, SubmissionTables $tables, int $peerLimit = 10, int $formLimit = 100, int $siteLimit = 500): SubmissionAdmissionStore {
    return new SubmissionAdmissionStore($db, $tables, new SubmissionRatePolicy(str_repeat('k', 32), $peerLimit, $formLimit, $siteLimit));
}

function admissionWorkerLine($stream): string {
    $deadline = microtime(true) + 15;
    $line = '';

    while (microtime(true) < $deadline) {
        $read = [$stream];
        $write = null;
        $except = null;
        $ready = stream_select($read, $write, $except, 1);

        if ($ready === false) {
            throw new RuntimeException('WORKER_READ_FAILED');
        }

        if ($ready === 0) {
            continue;
        }

        $byte = fread($stream, 1);

        if ($byte === false || $byte === '') {
            throw new RuntimeException('WORKER_ENDED_EARLY');
        }

        if ($byte === "\n") {
            return $line;
        }

        $line .= $byte;

        if (strlen($line) > 4096) {
            throw new RuntimeException('WORKER_OUTPUT_TOO_LARGE');
        }
    }

    throw new RuntimeException('WORKER_TIMEOUT');
}

function admissionStartWorker(array $input): array
{
    $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/WordPress/SubmissionAdmissionWorker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('WORKER_START_FAILED');
    }

    try {
        fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR)."\n");
        fflush($pipes[0]);

        if (admissionWorkerLine($pipes[1]) !== 'READY') {
            throw new RuntimeException('WORKER_NOT_READY');
        }

        return ['process' => $process, 'pipes' => $pipes];
    } catch (Throwable $e) {
        proc_terminate($process);

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        proc_close($process);
        throw $e;
    }
}

function admissionStopWorker(array $worker): void {
    if (is_resource($worker['process'])) {
        if (proc_get_status($worker['process'])['running']) {
            proc_terminate($worker['process']);
        }

        foreach ($worker['pipes'] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        proc_close($worker['process']);
    }
}

function deliveryTestRequest(stdClass $values ): ParsedSubmission {
    $d = submissionTestDocument($values);
    $d->fm_request_id = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';

    return (new PublicSubmissionParser())->parse(json_encode($d, JSON_THROW_ON_ERROR), 'application/json');
}

function deliveryTestSubmit(SubmissionDeliveryCoordinator $coordinator, array $changes = []): string 
{
    return $coordinator->submit(...array_replace([
        'form' => contextTestForm(),
        'placement' => contextTestPlacement(),
        'request' => deliveryTestRequest((object) ['email' => 'private@example.com']),
        'deployedKeys' => ['email'],
        'visitorScope' => str_repeat('s', 64),
        'directPeer' => '192.0.2.1',
        'destinationId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
        'destinationRevision' => 1,
        'locale' => 'en_US',
        'now' => 1000
    ], $changes));
}

function handlerTestSubmit(SubmissionRequestHandler $handler, SubmissionDeployment $deployment, string $cookie, array $render, array $changes = []): SubmissionHttpResponse {
    $document = submissionTestDocument((object) ['email' => 'private@example.com']);
    $document->fm_request_id = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
    $document->fm_context = $render['context'];
    $document->_wpnonce = $render['nonce'];

    foreach ($changes as $key => $value) {
        $document->{$key} = $value;
    }

    $stream = fopen('php://temp', 'w+');

    if ($stream === false) {
        throw new RuntimeException('TEST_STREAM_FAILED');
    }

    try {
        fwrite($stream, json_encode($document, JSON_THROW_ON_ERROR));
        rewind($stream);

        return $handler->submit('POST', '', 'application/json', $stream, $deployment->context->pageId, $deployment->context->placementId, $cookie, '192.0.2.1', time());
    } finally {
        fclose($stream);
    }
}

function handlerTestOrigin(): string {
    $p = parse_url(home_url('/'));

    if ($p === false || !isset($p['scheme'], $p['host'])) {
        throw new RuntimeException('INVALID_TEST_HOME_URL');
    }

    return $p['scheme'].'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
}

function testerPageOutput(JsonTesterPage $page): string {
    ob_start();

    try {
        $page->render();

        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
}

function testerPost(string $json, ?string $nonce = null): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = wp_slash(['_wpnonce' => $nonce ?? wp_create_nonce(JsonTesterPage::ACTION), 'fm_forms_json' => $json]);
}

function testerTextarea(string $html): string {
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $textarea = (new DOMXPath($document))->query('//textarea[@id="fm_forms_json"]');

    if ($textarea === false || $textarea->length !== 1) {
        throw new RuntimeException('TEST_TEXTAREA_MISSING');
    }

    $node = $textarea->item(0);

    if ($node === null) {
        throw new RuntimeException('TEST_TEXTAREA_MISSING');
    }

    return $node->textContent;
}

function manualWorkflowTest(WordPressCatalogueStore $store ): ManualCatalogueWorkflow {
    $sequence = 0;

    return new ManualCatalogueWorkflow($store, new ManualImportReviewToken(str_repeat('k', 32)), static function() use(&$sequence): string {
        $sequence++;

        $id = 'f0000000-0000-4000-8000-'.str_pad((string) $sequence, 12, '0', STR_PAD_LEFT);

        expect(CanonicalFormRecord::isUuid($id), 'Generated fixture UUID: '.$id)->toBeTrue();

        return $id;
    });
}

/** @param array<string, mixed> $fields */
function manualPagePost(string $intent, array $fields = [], ?string $nonce = null): void {
    $create = $intent === 'create';
    $action = $create ? ManualImportPage::CREATE_ACTION : ManualImportPage::IMPORT_ACTION;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = wp_slash(array_replace($fields, ['fm_intent' => $intent, ($create ? 'fm_create_nonce' : 'fm_import_nonce') => $nonce ?? wp_create_nonce($action)]));
}

/** @return array{html: string, redirect: ?string} */
function manualPageRun(ManualImportPage|SettingsNavigation $page): array {
    ob_start();
    $redirect = null;

    try {
        try {
            $page->render();
        } catch (ManualImportTestRedirect $e) {
            $redirect = $e->url;
        }

        return ['html' => (string) ob_get_contents(), 'redirect' => $redirect];
    } finally {
        ob_end_clean();
    }
}

function manualPageReviewToken(string $html): string {
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $nodes = (new DOMXPath($dom))->query('//input[@name="fm_review_token"]');
    $node = $nodes === false ? null : $nodes->item(0);

    return $node instanceof DOMElement ? $node->getAttribute('value') : '';
}

function editorProjectionRecord(?stdClass $definition = null, string $state = 'draft', bool $present = true): CanonicalFormRecord {
    return sourceImportRecord('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000002', $definition ?? sourceImportDefinition(), $state, $present);
}

function editorRestRecord(int $number = 1, ?stdClass $definition = null, string $state = 'draft', bool $present = true): CanonicalFormRecord {
    return sourceImportRecord('b0000000-0000-4000-8000-'.str_pad((string) $number, 12, '0', STR_PAD_LEFT), 'a0000000-0000-4000-8000-000000000001', $definition ?? sourceImportDefinition('form_'.$number),
        $state, $present);
}

function editorRestSave(WordPressCatalogueStore $store, CanonicalFormRecord $record): void {
    $store->transaction(function() use($store, $record): void {
        $store->lockSource($record->sourceId);
        $store->save($record);
    });
}

/** @param array<string, mixed> $params */
function editorRestRequest(string $route, array $params = [], ?string $nonce = null): WP_REST_Response {
    $request = new WP_REST_Request('GET', $route);
    $request->set_query_params($params);

    unset($_REQUEST['_wpnonce']);
    $nonce ??= wp_create_nonce('wp_rest');

    if ($nonce === '') {
        unset($_SERVER['HTTP_X_WP_NONCE']);
    } else {
        $_SERVER['HTTP_X_WP_NONCE'] = $nonce;
        $request->set_header('X-WP-Nonce', $nonce);
    }

    $GLOBALS['wp_rest_auth_cookie'] = true;
    $server = rest_get_server();
    $auth = $server->check_authentication();
    $response = is_wp_error($auth) ? rest_convert_error_to_response($auth) : $server->dispatch($request);
    $response = apply_filters('rest_post_dispatch', $response, $server, $request);

    if (!$response instanceof WP_REST_Response) {
        throw new RuntimeException('TEST_REST_RESPONSE_INVALID');
    }

    return $response;
}

/** @param array<string, mixed> $properties */
function fieldRendererTest(array $properties = [], string $locale = 'en_US'): CanonicalFieldRenderer {
    $definition = sourceImportDefinition();
    $definition->fields = [(object) array_replace(['key' => 'answer', 'type' => 'text', 'label' => (object) ['en_US' => 'Answer'], 'required' => false], $properties)];

    return new CanonicalFieldRenderer(editorProjectionRecord($definition, state: 'active'), $locale);
}

function fieldRenderNodes(string $html, string $query): DOMNodeList
{
    $document = new DOMDocument();
    $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $nodes = (new DOMXPath($document))->query($query);

    if ($nodes === false) {
        throw new RuntimeException('TEST_DOM_QUERY_INVALID');
    }

    return $nodes;
}

function fieldRenderElement(string $html, string $query): DOMElement
{
    $node = fieldRenderNodes($html, $query)->item(0);

    if (!$node instanceof DOMElement) {
        throw new RuntimeException('TEST_DOM_ELEMENT_MISSING');
    }

    return $node;
}

function placementTestInput(mixed $key = 'email', array $attributes = []): array {
    return ['blockName' => 'filemaker/input', 'attrs' => array_replace(['inputKey' => $key], $attributes), 'innerBlocks' => []];
}

function placementTestBlock(array $children = [], array $attributes = []): array {
    return ['blockName' => 'filemaker/form', 'attrs' => array_replace(['canonicalFormId' => 'f0000000-0000-4000-8000-000000000001', 'formId' => 0], $attributes), 'innerBlocks' => $children];
}

function placementTestContent(string $children = '<!-- wp:filemaker/input {"inputKey":"email"} /-->'): string {
    return '<!-- wp:filemaker/form {"canonicalFormId":"f0000000-0000-4000-8000-000000000001"} -->'.$children.'<!-- /wp:filemaker/form -->';
}

function publicPlacementFixture(string $content, ?Closure $find = null): array {
    $page = wordpressAccessPost(['post_content' => $content]);
    $GLOBALS['post'] = get_post($page);
    $reader = new WordPressSavedPlacementReader($find ?? static fn(string $id) => editorProjectionRecord(state: 'active'), new SavedPlacementIndex(str_repeat('k', 32)));
    $snapshot = $reader->snapshot(get_current_blog_id(), $page);

    if ($snapshot === null || $snapshot['index']['placements'] === []) {
        throw new RuntimeException('Expected an accessible saved placement fixture.');
    }

    $id = array_key_first($snapshot['index']['placements']);

    return ['reader' => $reader, 'page' => $page, 'id' => $id, 'block' => $snapshot['index']['blocks'][0]];
}

function publicPlacementRender(string $content, ?Closure $find = null): string {
    $fixture = publicPlacementFixture($content, $find);
    $bridge = new CanonicalPublicBlocks($fixture['reader']);
    $bridge->register();

    try {
        return do_blocks($bridge->prepareContent(get_post($fixture['page'])->post_content));
    } finally {
        remove_filter('the_content', [$bridge, 'prepareContent'], 8);
        remove_filter('pre_render_block', [$bridge, 'render'], 10);
    }
}

function inboxTestEnvelope(array $changes = []): string
{
    $form = editorProjectionRecord(state: 'active');

    return json_encode((object) array_replace([
        'kind' => 'fm_forms.submission',
        'schema_version' => 1,
        'request_id' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee',
        'form' => (object) [
            'id' => $form->id,
            'key' => $form->key,
            'revision' => $form->revision
        ],
        'locale' => 'en_US',
        'submitted_at' => '2026-11-17T08:00:00Z',
        'values' => (object) ['email' => 'private@example.com'],
    ], $changes), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
}

function inboxTestEntry(array $changes = []): LocalInboxEntry {
    $form = editorProjectionRecord(state: 'active');
    
    return LocalInboxEntry::fromSubmission(...array_replace([
        'form' => $form,
        'context' => contextTestPlacement($form),
        'deployedKeys' => ['email'],
        'envelope' => inboxTestEnvelope(),
        'destinationId' => 'dddddddd-dddd-4ddd-8ddd-dddddddddddd',
        'destinationRevision' => 1,
        'policy' => new LocalInboxPolicy(90),
        'now' => 1794902400,
        'secret' => str_repeat('k', 32)
    ], $changes));
}

function inboxStartWorker(array $input): array
{
    $process = proc_open([PHP_BINARY, __DIR__.'/Fixtures/WordPress/LocalInboxWorker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('WORKER_START_FAILED');
    }

    $worker = ['process' => $process, 'pipes' => $pipes];

    try {
        fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR)."\n");
        fflush($pipes[0]);

        if (admissionWorkerLine($pipes[1]) !== 'READY') {
            throw new RuntimeException('WORKER_NOT_READY');
        }

        return $worker;
    } catch (Throwable $e) {
        admissionStopWorker($worker);

        throw $e;
    }
}

function inboxAdminEntry(int $number = 1, array $changes = []): LocalInboxEntry {
    return inboxTestEntry(array_replace([
        'envelope' => inboxTestEnvelope(['request_id' => 'e0000000-0000-4000-8000-'.str_pad((string) $number, 12, '0', STR_PAD_LEFT)])
    ], $changes));
}

function inboxPageRun(LocalInboxPage $page): array {
    ob_start();
    $redirect = null;

    try {
        try {
            $page->render();
        } catch (InboxTestRedirect $e) {
            $redirect = $e->url;
        }

        return ['html' => (string) ob_get_contents(), 'redirect' => $redirect];
    } finally {
        ob_end_clean();
    }
}

function inboxPagePost(string $intent, array $fields = [], ?string $nonce = null): void {
    $action = LocalInboxPage::ACTION.":$intent";

    if ($intent === 'erase') {
        $action .= ':'.($fields['request_id'] ?? '');
    }

    $_SERVER['REQUEST_METHOD'] = 'POST';

    $_POST = wp_slash(array_replace($fields, ['intent' => $intent, '_wpnonce' => $nonce ?? wp_create_nonce($action)]));
}

function localFormsPageRun(LocalFormsPage $page): array {
    ob_start();
    $redirect = null;

    try {
        try {
            $page->render();
        } catch (InboxTestRedirect $e) {
            $redirect = $e->url;
        }

        return ['html' => (string) ob_get_contents(), 'redirect' => $redirect];
    } finally {
        ob_end_clean();
    }
}

function localFormsPagePost(array $fields, ?string $nonce = null): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = wp_slash(array_replace($fields, ['_wpnonce' => $nonce ?? wp_create_nonce(LocalFormsPage::ACTION)]));
}

function localEndpointDispatch(LocalSubmissionEndpoints $endpoints, string $operation, array $fixture, string $body = '', string $cookie = '', array $serverChanges = []): SubmissionHttpResponse {
    $stream = fopen('php://temp', 'w+');

    if ($stream === false) {
        throw new RuntimeException('TEST_STREAM_FAILED');
    }

    try {
        fwrite($stream, $body);
        rewind($stream);

        return $endpoints->dispatch($operation, array_replace([
            'REQUEST_METHOD' => 'POST',
            'HTTP_ORIGIN' => handlerTestOrigin(),
            'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            'CONTENT_LENGTH' => (string) strlen($body),
            'REMOTE_ADDR' => '192.0.2.1'
        ], $serverChanges), [
            'fm_page' => (string) $fixture['page'],
            'fm_placement' => $fixture['id']
        ],[
            WordPressSubmissionAccess::COOKIE_NAME => $cookie 
        ], $stream, time());
    } finally {
        fclose($stream);
    }
}

function localEndpointFormBody(string $html, array $values): string {
    $pairs = [];

    foreach (fieldRenderNodes($html, '//form//input[@type="hidden" or @name="fm_honeypot"]') as $input) {
        $pairs[] = rawurlencode($input->getAttribute('name')).'='.rawurlencode($input->getAttribute('value'));
    }

    foreach ($values as $key => $value) {
        foreach (is_array($value) ? $value : [$value] as $item) {
            $name = 'values['.$key.']'.(is_array($value) ? '[]' : '');
            $pairs[] = rawurlencode($name).'='.rawurlencode($item);
        }
    }

    return implode('&', $pairs);
}

function connectionTestInput(array $changes = []): array {
    return array_replace([
        'id' => '',
        'revision' => '0',
        'name' => 'Primary FileMaker',
        'base_url' => 'https://fm.example.test',
        'enabled' => '1',
        'secret_action' => 'replace',
        'username' => 'private-api-user',
        'password' => ' private-api-password ',
        'connector' => 'data_api'
    ], $changes);
}

function connectionWorkflowSave(ConnectionAdminWorkflow $workflow, array $changes = []): array 
{
    return $workflow->save('POST', wp_create_nonce(ConnectionAdminWorkflow::ACTION), connectionTestInput($changes));
}

function connectionsPagePost(array $changes = []): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_FILES = [];
    $_POST = wp_slash(array_replace(connectionTestInput($changes), ['_wpnonce' => wp_create_nonce(ConnectionAdminWorkflow::ACTION)]));
}

function connectionsPageRun(ConnectionsPage $page): array {
    ob_start();
    $redirect = null;

    try {
        try {
            $page->render();
        } catch (ConnectionsTestRedirect $e) {
            $redirect = $e->url;
        }

        return ['html' => (string) ob_get_contents(), 'redirect' => $redirect];
    } finally {
        ob_end_clean();
    }
}

function dataApiTransportRequest(DataApiTransport $transport, array $changes = []): array {
    return $transport->request(...array_replace([
        'connectionId' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'baseUrl' => 'https://fm.example.com',
        'method' => 'POST',
        'path' => '/fmi/data/v2/databases/Test/sessions',
        'authorization' => 'Basic '.base64_encode('api:private-password'),
        'body' => '{}'
    ], $changes));
}

function dataApiProtocolReply(?string $token = null, int $status = 200, string $code = '0'): array {
    $headers = ['Content-Type' => 'application/json'];
    $response = (object) [];

    if ($token !== null) {
        $headers['X-FM-Data-Access-Token'] = $token;
        $response->token = $token;
    }

    return [
        'status' => $status,
        'headers' => $headers,
        'body' => json_encode((object) ['response' => $response, 'messages' => [(object) ['code' => $code, 'message' => 'Test']]], JSON_THROW_ON_ERROR)
    ];
}

function connectionProbeTestWorkflow(ConnectionStore $store, QueuedDataApiExecutor $executor): ConnectionAdminWorkflow {
    $transport = new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($executor));

    return new ConnectionAdminWorkflow(
        static fn(): ConnectionStore => $store,
        static fn(ConnectionStore $current): DataApiConnectionProbe => new DataApiConnectionProbe($current, $transport)
    );
}

function connectionWorkflowTest(ConnectionAdminWorkflow $workflow, string $id, int $revision = 1, string $database = 'Test File'): array {
    return $workflow->test('POST', wp_create_nonce(ConnectionAdminWorkflow::TEST_ACTION), ['id' => $id, 'revision' => (string) $revision, 'database' => $database]);
}

function connectionsPageTestPost(string $id, int $revision = 1, string $database = 'Test File'): void {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_FILES = [];
    $_POST = wp_slash([
        'intent' => 'test',
        'id' => $id,
        'revision' => (string) $revision,
        'database' => $database,
        '_wpnonce' => wp_create_nonce(ConnectionAdminWorkflow::TEST_ACTION)
    ]);
}

function dataApiTestSession(ConnectionStore $store, QueuedDataApiExecutor $executor, string $id, int $revision = 1, string $database = 'Test File', ?Closure $clock = null): DataApiSession {
    $transport = new DataApiTransport(new ConnectionNetworkPolicy(), static fn(string $host): array => ['93.184.216.34'], Closure::fromCallable($executor));

    return new DataApiSession($store, $transport, get_current_blog_id(), $id, $revision, $database, $clock);
}

function dataApiScriptReply(string $result, string $scriptError = '0', string $apiCode = '0'): array {
    return [
        'status' => 200,
        'headers' => ['Content-Type' => 'application/json'],
        'body' => json_encode((object) [
            'response' => (object) ['scriptError' => $scriptError, 'scriptResult' => $result],
            'messages' => [(object) ['code' => $apiCode, 'message' => 'Test']]
        ], JSON_THROW_ON_ERROR),
    ];
}

/**
 * @param array<string, mixed> $changes
 * @return array<string, mixed>
 */
function scriptSourceTestInput(array $changes = []): array
{
    return array_replace([
        'id' => '',
        'generation' => '0',
        'name' => 'Server forms',
        'connection_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
        'database' => 'Forms',
        'layout' => 'API',
        'script' => 'Generate Catalogue',
        'parameter_set' => '0',
        'parameter' => '',
        'format' => 'canonical',
        'legacy_locale' => '',
    ], $changes);
}

function scriptSourceWorkflowSave(ScriptSourceAdminWorkflow $workflow, string $connectionId, array $changes = []): array {
    return $workflow->save('POST', wp_create_nonce(ScriptSourceAdminWorkflow::ACTION), scriptSourceTestInput(array_replace(['connection_id' => $connectionId], $changes)));
}

function scriptImportPreview(ScriptImportWorkflow $workflow, string $sourceId, int $generation = 1): array {
    return $workflow->preview('POST', wp_create_nonce(ScriptImportWorkflow::PREVIEW_ACTION), $sourceId, $generation);
}

function scriptImportApply(ScriptImportWorkflow $workflow, string $sourceId, string $token): array {
    return $workflow->apply('POST', wp_create_nonce(ScriptImportWorkflow::APPLY_ACTION), $sourceId, $token);
}

function connectionDependencyFixture(CatalogueConnection $db, string $prefix, string $kind, string $connectionId): string {
    $tables = new CatalogueTables($prefix);
    CatalogueSchema::install($db, $tables);

    $targets = new DataApiFormTargetStore($db, $tables);
    $targets->install();

    if ($kind === 'target') {
        $configuration = json_encode([
            'connectionId' => $connectionId,
            'database' => 'Test File',
            'layout' => 'Incoming',
            'mode' => 'layout',
            'mapping' => (object) ['email' => 'Email'],
            'script' => '',
            'scriptParameter' => '',
            'scriptPayload' => 'manual'
        ], JSON_THROW_ON_ERROR);

        $db->insert($targets->table(), [
            'site_id' => get_current_blog_id(),
            'form_id' => wp_generate_uuid4(),
            'revision' => 1,
            'configuration_json' => $configuration
        ], ['%d', '%s', '%d', '%s']);

        return $targets->table();
    }

    if (!in_array($kind, ['assistant', 'script'], true)) {
        throw new InvalidArgumentException('UNKNOWN_DEPENDENCY_FIXTURE');
    }

    $configuration = $kind === 'script' ? (new ScriptSourceDefinition($connectionId, 'Test File', 'API', 'SyncForms', null, 'canonical', null))->toJson()
        : json_encode(['connection_id' => $connectionId, 'database' => 'Test File', 'layout' => 'API', 'fields' => (object) ['email' => 'Email']], JSON_THROW_ON_ERROR);

    $db->insert($tables->sources, [
        'id' => wp_generate_uuid4(),
        'name' => 'Retained import configuration',
        'format' => 'canonical',
        'generation' => 1,
        'method' => $kind,
        'configuration_json' => $configuration
    ], ['%s', '%s', '%s', '%d', '%s', '%s']);

    return $tables->sources;
}

function odataCatalogueReply(string $json, int $code = 0): array {
    return [
        'status' => 200,
        'headers' => ['Content-Type' => 'application/json'],
        'body' => json_encode(['scriptResult' => ['code' => $code, 'resultParameter' => $json]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
    ];
}

function scriptImportSync(ScriptImportWorkflow $workflow, string $sourceId, int $generation = 1): array {
    return $workflow->sync('POST', wp_create_nonce(ScriptImportWorkflow::SYNC_ACTION), $sourceId, $generation);
}

function odataAssistantMetadataXml(): string
{
    return <<<'XML'
<edmx:Edmx xmlns:edmx="http://docs.oasis-open.org/odata/ns/edmx" Version="4.0">
  <edmx:DataServices>
    <Schema xmlns="http://docs.oasis-open.org/odata/ns/edm" Namespace="TestModel">
      <EntityType Name="Incoming">
        <Property Name="Email" Type="Edm.String" Nullable="false" MaxLength="80"/>
        <Property Name="Age" Type="Edm.Int32"/>
        <Property Name="Generated" Type="Edm.String">
          <Annotation Term="com.filemaker.odata.AutoGenerated" Bool="true"/>
        </Property>
        <Property Name="GlobalValue" Type="Edm.String">
          <Annotation Term="com.filemaker.odata.Global" Bool="true"/>
        </Property>
        <Property Name="Calculated" Type="Edm.String">
          <Annotation Term="com.filemaker.odata.Computed" Bool="true"/>
        </Property>
        <Property Name="Repeated" Type="Edm.String">
          <Annotation Term="com.filemaker.odata.MaxRepetitions" Int="2"/>
        </Property>
        <Property Name="Photo" Type="Edm.Binary"/>
      </EntityType>
      <EntityContainer Name="Container">
        <EntitySet Name="Incoming" EntityType="TestModel.Incoming"/>
      </EntityContainer>
    </Schema>
  </edmx:DataServices>
</edmx:Edmx>
XML;
}

function scriptDeliveryResultJson(string $requestId, string $status = 'accepted', string $recordId = ''): string {
    return json_encode(['kind' => 'fm_forms.delivery_result', 'schema_version' => 1, 'request_id' => $requestId, 'status' => $status, 'record_id' => $recordId], JSON_THROW_ON_ERROR);
}

function syncFormsView(array $overrides = []): string {
    $connection = ['id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'name' => 'Forms server', 'base_url' => 'https://fm.example.test', 'connector' => 'odata'];
    $data = array_replace([
        'url' => SettingsNavigation::url('sources'),
        'error' => null,
        'available' => true,
        'nextUrl' => null,
        'listing' => [],
        'source' => null,
        'fields' => ['name' => '', 'connection_id' => '', 'database' => '', 'layout' => '', 'script' => ''],
        'labels' => ['name' => 'Setup name', 'connection_id' => 'Connection', 'database' => 'FileMaker database', 'layout' => 'Layout', 'script' => 'Script'],
        'connections' => [$connection],
        'assistantConnections' => [$connection],
        'scriptConnections' => [$connection],
        'scriptConnector' => 'odata',
        'syncResult' => null,
        'assistant' => ['connection' => '', 'database' => '', 'files' => [], 'layouts' => [], 'layout' => '', 'fields' => []],
        'assistantFormId' => '',
        'assistantFormRevision' => 0,
        'assistantFormName' => '',
        'assistantSavedFields' => [],
        'method' => 'assistant',
    ], $overrides);

    ob_start();

    try {
        (static function(array $variables): void {
            extract($variables, EXTR_SKIP);
            require dirname(__DIR__).'/src/Admin/Views/script-sources.php';
        })($data);

        return (string) ob_get_contents();

    } finally {
        ob_end_clean();
        
    }
}