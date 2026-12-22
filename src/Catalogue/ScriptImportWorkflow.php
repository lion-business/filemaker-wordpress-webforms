<?php

declare(strict_types=1);

namespace FileMakerForms\Catalogue;

use Closure;
use FileMakerForms\Connections\ConnectionSchema;
use FileMakerForms\Connections\ConnectionStore;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Contracts\StrictJsonDecoder;
use FileMakerForms\Security\AdminActionGuard;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Counts from SourceCatalogueImporter
 * @phpstan-import-type Change from SourceCatalogueImporter
 * @phpstan-type Preview array{
 *   counts: Counts,
 *   changes: list<Change>,
 *   token: string
 * }
 * @phpstan-type Snapshot array{
 *   source: string,
 *   generation: int,
 *   connection: string,
 *   revision: int,
 *   configuration: string,
 *   json: string,
 *   mappings: string,
 *   token: string
 * }
 */
final class ScriptImportWorkflow
{
    public const PREVIEW_ACTION = 'filemaker_forms_script_preview';
    public const APPLY_ACTION = 'filemaker_forms_script_apply';
    public const DISCARD_ACTION = 'filemaker_forms_script_discard';
    public const SYNC_ACTION = 'filemaker_forms_sync_catalogue';
    private readonly ScriptSourceStore $sources;
    private readonly ConnectionStore $connections;
    private readonly SourceCatalogueImporter $importer;
    private readonly ManualImportReviewToken $tokens;
    private readonly string $key;
    /** @var Closure(ScriptSourceDefinition, int): string */
    private readonly Closure $fetch;
    /** @var Closure(): int */
    private readonly Closure $clock;
    /** @var Closure(): string */
    private readonly Closure $actor;

    /**
     * @param (Closure(ScriptSourceDefinition, int): string)|null $fetch
     * @param (Closure(): int)|null $clock
     * @param (Closure(): string)|null $actor
     */
    public function __construct(private readonly CatalogueConnection $db, private readonly CatalogueTables $tables, string $secret, ?Closure $fetch = null, ?Closure $clock = null, ?Closure $actor = null) 
    {
        if (strlen($secret) < 32) {
            throw new InvalidArgumentException('SCRIPT_IMPORT_SECRET_REQUIRED');
        }

        $this->key = hash_hmac('sha256', 'filemaker-forms:script-import:v1', $secret, true);
        $this->tokens = new ManualImportReviewToken($this->key);
        $this->sources = new ScriptSourceStore($db, $tables);
        $this->connections = new ConnectionStore($db, $tables->prefix);
        $this->importer = new SourceCatalogueImporter(new WordPressCatalogueStore($db, $tables), static fn(): string => wp_generate_uuid4());
        
        $this->fetch = $fetch ?? function(ScriptSourceDefinition $definition, int $revision): string {
            return (new ScriptCatalogueFetcher($this->connections))->fetch(get_current_blog_id(), $definition, $revision);
        };

        $this->clock = $clock ?? static fn(): int => time();
        $this->actor = $actor ?? static function(): string {
            $user = get_current_user_id();
            $session = wp_get_session_token();

            if ($user < 1 || $session === '') {
                throw new RuntimeException('ADMIN_SESSION_REQUIRED');
            }

            return hash('sha256', json_encode([get_current_blog_id(), $user, $session], JSON_THROW_ON_ERROR));
        };
    }

    /** @return Preview */
    public function preview(string $method, string $nonce, string $sourceId, int $expectedGeneration): array 
    {
        $this->authorize($method, $nonce, self::PREVIEW_ACTION);
        $this->identity($sourceId);
        $actor = $this->actorScope();
        $cacheKey = $this->cacheKey($actor);

        delete_transient($cacheKey);

        $source = $this->sources->find($sourceId);

        if ($source === null || $source['generation'] !== $expectedGeneration) {
            throw new ContractViolation('SOURCE_CHANGED');
        }

        $definition = $source['definition'];
        $connection = $this->connections->find(get_current_blog_id(), $definition->connectionId);

        if ($connection === null || !$connection['enabled'] || !$connection['has_credentials']) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        $definition->assertForConnector($connection['connector']);
        $raw = ($this->fetch)($definition, $connection['revision']);
        $normalized = (new ScriptCatalogueNormalizer())->normalize($raw, $definition);
        $mappings = $this->mergeMappings($sourceId, $normalized['mappings']);
        $mappingJson = CanonicalDefinitionJson::encode($mappings);

        if (strlen($mappingJson) > StrictJsonDecoder::MAX_BYTES) {
            throw new ContractViolation('LEGACY_MAPPING_TOO_LARGE');
        }

        $snapshot = [
            'source' => $sourceId,
            'generation' => $expectedGeneration,
            'connection' => $definition->connectionId,
            'revision' => $connection['revision'],
            'configuration' => $this->configurationDigest($definition),
            'json' => $normalized['json'],
            'mappings' => $mappingJson,
            'token' => ''
        ];

        $preview = $this->importer->preview($sourceId, $expectedGeneration, $snapshot['json'], $this->guard($snapshot));
        $snapshot['token'] = $this->tokens->issue(get_current_blog_id(), $this->reviewScope($actor, $snapshot), $sourceId, $expectedGeneration, $snapshot['json'], $preview['plan_digest'], ($this->clock)());

        if (!set_transient($cacheKey, $snapshot, ManualImportReviewToken::LIFETIME)) {
            throw new RuntimeException('IMPORT_PREVIEW_STORAGE_FAILED');
        }

        return ['counts' => $preview['counts'], 'changes' => $preview['changes'], 'token' => $snapshot['token']];
    }

    /** @return Preview|null */
    public function review(string $sourceId): ?array
    {
        $this->permission();
        $this->identity($sourceId);
        $actor = $this->actorScope();
        $raw = get_transient($this->cacheKey($actor));

        if ($raw === false) {
            return null;
        }

        $snapshot = $this->snapshot($raw);

        if ($snapshot['source'] !== $sourceId) {
            return null;
        }

        $review = $this->verify($actor, $snapshot, $snapshot['token']);
        $preview = $this->importer->preview($sourceId, $review['generation'], $snapshot['json'], $this->guard($snapshot));

        if (!hash_equals($review['plan'], $preview['plan_digest'])) {
            throw new ContractViolation('IMPORT_PREVIEW_CHANGED');
        }

        return ['counts' => $preview['counts'], 'changes' => $preview['changes'], 'token' => $snapshot['token']];
    }

    /** @return Counts */
    public function apply(string $method, string $nonce, string $sourceId, string $token): array 
    {
        $this->authorize($method, $nonce, self::APPLY_ACTION);
        $this->identity($sourceId);
        $actor = $this->actorScope();
        $cacheKey = $this->cacheKey($actor);
        $snapshot = $this->snapshot(get_transient($cacheKey));

        if ($snapshot['source'] !== $sourceId) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        $review = $this->verify($actor, $snapshot, $token);
        $counts = $this->importer->applyPreview($sourceId, $review['generation'], $snapshot['json'], $review['plan'], $this->guard($snapshot), function() use($sourceId, $snapshot): void {
            $this->db->run($this->db->sql("UPDATE `{$this->tables->sources}` SET import_mapping_json=%s WHERE id=%s AND generation=%d", $snapshot['mappings'], $sourceId, $snapshot['generation']));

            $stored = $this->db->scalar($this->db->sql("SELECT import_mapping_json FROM `{$this->tables->sources}` WHERE id=%s", $sourceId));

            if ($stored !== $snapshot['mappings']) {
                throw new RuntimeException('IMPORT_MAPPING_SAVE_UNCONFIRMED');
            }
        });

        try {
            delete_transient($cacheKey);
        } catch (Throwable) {
            // Do not misreport an already committed import as failed.
        }

        return $counts;
    }

    public function discard(string $method, string $nonce): void
    {
        $this->authorize($method, $nonce, self::DISCARD_ACTION);
        delete_transient($this->cacheKey($this->actorScope()));
    }

    /** @return Counts */
    public function sync(string $method, string $nonce, string $sourceId, int $expectedGeneration): array 
    {
        $this->authorize($method, $nonce, self::SYNC_ACTION);
        $this->identity($sourceId);

        $source = $this->sources->find($sourceId);

        if ($source === null || $source['generation'] !== $expectedGeneration) {
            throw new ContractViolation('SOURCE_CHANGED');
        }

        $definition = $source['definition'];

        if ($definition->format !== 'canonical') {
            throw new ContractViolation('SCRIPT_CATALOGUE_FORMAT_REQUIRED');
        }

        $connection = $this->connections->find(get_current_blog_id(), $definition->connectionId);

        if ($connection === null || !$connection['enabled'] || !$connection['has_credentials']) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        $definition->assertForConnector($connection['connector']);
        $json = ($this->fetch)($definition, $connection['revision']);

        return $this->importer->syncReturnedForms($sourceId, $expectedGeneration, $json, $this->guard([
            'source' => $sourceId,
            'generation' => $expectedGeneration,
            'connection' => $definition->connectionId,
            'revision' => $connection['revision'],
            'configuration' => $this->configurationDigest($definition),
            'json' => $json,
            'mappings' => '{}',
            'token' => ''
        ]));
    }

    /**
     * @param Snapshot $snapshot
     * @return Closure(): void
     */
    private function guard(array $snapshot): Closure
    {
        return function() use($snapshot): void {
            $source = $this->sources->find($snapshot['source']);

            if ($source === null || $source['generation'] !== $snapshot['generation'] || !hash_equals($snapshot['configuration'], $this->configurationDigest($source['definition']))
                || $source['definition']->connectionId !== $snapshot['connection']) {
                throw new ContractViolation('SOURCE_CHANGED');
            }

            $table = ConnectionSchema::table($this->tables->prefix);
            $rows = $this->db->rows($this->db->sql("SELECT revision,enabled,connector,auth_mode, CASE WHEN secret_box='' THEN 0 ELSE 1 END AS credentials FROM `{$table}` WHERE site_id=%d AND id=%s FOR UPDATE",
                get_current_blog_id(), $snapshot['connection']));

            if (count($rows) !== 1 || (int) $rows[0]['revision'] !== $snapshot['revision'] || (int) $rows[0]['enabled'] !== 1 || (int) $rows[0]['credentials'] !== 1 || $rows[0]['auth_mode'] !== 'basic'
                || !in_array($rows[0]['connector'], ['data_api', 'odata'], true)) {
                throw new ContractViolation('CONNECTION_CHANGED');
            }

            $source['definition']->assertForConnector((string) $rows[0]['connector']);
        };
    }

    private function mergeMappings(string $sourceId, stdClass $incoming): stdClass
    {
        $raw = $this->db->scalar($this->db->sql("SELECT LEFT(CAST(import_mapping_json AS BINARY),%d) FROM `{$this->tables->sources}` WHERE id=%s", StrictJsonDecoder::MAX_BYTES + 1, $sourceId));
        $merged = $raw === null ? new stdClass() : (new StrictJsonDecoder())->decode($raw);

        if (!$merged instanceof stdClass) {
            throw new RuntimeException('LEGACY_MAPPING_INVALID');
        }

        foreach (get_object_vars($incoming) as $key => $mapping) {
            $previous = $merged->{$key} ?? null;

            if ($previous !== null && (!$previous instanceof stdClass || !$mapping instanceof stdClass || ($previous->external_id ?? null) !== ($mapping->external_id ?? null) 
                || ($previous->legacy_form_key ?? null) !== ($mapping->legacy_form_key ?? null))) {
                throw new ContractViolation('LEGACY_SOURCE_IDENTITY_CHANGED');
            }

            $merged->{$key} = $mapping;
        }

        if (count(get_object_vars($merged)) > 200) {
            throw new ContractViolation('LEGACY_MAPPING_TOO_LARGE');
        }

        $externalIds = [];

        foreach (get_object_vars($merged) as $key => $mapping) {
            if (!$mapping instanceof stdClass || !is_string($mapping->external_id ?? null) || preg_match('/^[1-9][0-9]{0,15}$/D', $mapping->external_id) !== 1 || !is_string($mapping->legacy_form_key ?? null)
                || !is_array($mapping->fields ?? null) || isset($externalIds[$mapping->external_id])) {
                throw new ContractViolation('LEGACY_SOURCE_IDENTITY_CHANGED');
            }

            $externalIds[$mapping->external_id] = $key;
        }

        return $merged;
    }

    private function configurationDigest(ScriptSourceDefinition $definition): string
    {
        return hash('sha256', CanonicalDefinitionJson::encode((object) ['configuration' => $definition->toJson(), 'format' => $definition->format, 'locale' => $definition->legacyLocale]));
    }

    /**
     * @param Snapshot $snapshot
     */
    private function reviewScope(string $actor, array $snapshot): string
    {
        return hash('sha256', CanonicalDefinitionJson::encode((object) [
            'actor' => $actor,
            'connection' => $snapshot['connection'],
            'revision' => $snapshot['revision'],
            'configuration' => $snapshot['configuration'],
            'mappings' => hash('sha256', $snapshot['mappings'])
        ]));
    }

    /**
     * @param Snapshot $snapshot
     * @return array{generation: int, plan: string}
     */
    private function verify(string $actor, array $snapshot, string $token): array
    {
        if (strlen($token) > 2048 || !hash_equals($snapshot['token'], $token)) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        $review = $this->tokens->verify($token, get_current_blog_id(), $this->reviewScope($actor, $snapshot), $snapshot['source'], $snapshot['json'], ($this->clock)());

        if ($review['generation'] !== $snapshot['generation']) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        return $review;
    }

    /** @return Snapshot */
    private function snapshot(mixed $value): array
    {
        if (!is_array($value) || count($value) !== 8) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        foreach (['source', 'connection', 'configuration', 'json', 'mappings', 'token'] as $field) {
            if (!is_string($value[$field] ?? null)) {
                throw new ContractViolation('IMPORT_PREVIEW_INVALID');
            }
        }

        if (!is_int($value['generation'] ?? null) || $value['generation'] < 0 || $value['generation'] >= 9007199254740991 || !is_int($value['revision'] ?? null) || $value['revision'] < 1
            || $value['revision'] > 9007199254740991 || !CanonicalFormRecord::isUuid((string) $value['source']) || !CanonicalFormRecord::isUuid((string) $value['connection'])
            || preg_match('/^[a-f0-9]{64}$/D', (string) $value['configuration']) !== 1 || strlen((string) $value['json']) > StrictJsonDecoder::MAX_BYTES
            || strlen((string) $value['mappings']) > StrictJsonDecoder::MAX_BYTES || strlen((string) $value['token']) > 2048) {
            throw new ContractViolation('IMPORT_PREVIEW_INVALID');
        }

        return [
            'source' => (string) $value['source'],
            'generation' => $value['generation'],
            'connection' => (string) $value['connection'],
            'revision' => $value['revision'],
            'configuration' => (string) $value['configuration'],
            'json' => (string) $value['json'],
            'mappings' => (string) $value['mappings'],
            'token' => (string) $value['token']
        ];
    }

    private function actorScope(): string
    {
        $scope = ($this->actor)();

        if (strlen($scope) < 32 || strlen($scope) > 512) {
            throw new RuntimeException('ADMIN_SESSION_REQUIRED');
        }

        return $scope;
    }

    private function cacheKey(string $actor): string
    {
        return 'fm_forms_script_preview_'.hash_hmac('sha256', get_current_blog_id().'|'.$actor, $this->key);
    }

    private function identity(string $sourceId): void
    {
        if (!CanonicalFormRecord::isUuid($sourceId)) {
            throw new InvalidArgumentException('SOURCE_ID_INVALID');
        }
    }

    private function authorize(string $method, string $nonce, string $action): void
    {
        (new AdminActionGuard())->authorize($method,
            static fn(): bool => current_user_can('manage_options'),
            static fn(): bool => strlen($nonce) <= 128 && in_array(wp_verify_nonce($nonce, $action), [1, 2], true)
        );

        $this->permission();
    }

    private function permission(): void
    {
        if (!current_user_can('manage_options')) {
            throw new RuntimeException('FORBIDDEN', 403);
        }

        if (is_multisite()) {
            throw new RuntimeException('SCRIPT_IMPORT_MULTISITE_UNSUPPORTED');
        }
    }
}