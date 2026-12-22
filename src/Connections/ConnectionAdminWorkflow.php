<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Security\AdminActionGuard;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Summary from ConnectionStore
 * @phpstan-import-type Result from DataApiConnectionProbe
 */
final class ConnectionAdminWorkflow
{
    public const ACTION = 'filemaker_forms_connection_save';
    /** @var Closure(): ConnectionStore */
    private readonly Closure $factory;
    public const TEST_ACTION = 'filemaker_forms_connection_test';
    /** @var Closure(ConnectionStore): (DataApiConnectionProbe|ConnectionProbe) */
    private readonly Closure $probeFactory;

    /**
     * @param (Closure(): ConnectionStore)|null $factory
     * @param (Closure(ConnectionStore): (DataApiConnectionProbe|ConnectionProbe))|null $probeFactory
     */
    public function __construct(?Closure $factory = null, ?Closure $probeFactory = null) 
    {
        $this->factory = $factory ?? static function(): ConnectionStore {
            global $wpdb;

            return new ConnectionStore(new CatalogueConnection(), $wpdb->prefix);
        };

        $this->probeFactory = $probeFactory ?? static fn(ConnectionStore $store): ConnectionProbe => new ConnectionProbe($store);
    }

    /** @return array{items: list<Summary>, next: ?string} */
    public function page(?string $after = null): array
    {
        $this->permission();

        return ($this->factory)()->page(get_current_blog_id(), $after);
    }

    /** @return Summary|null */
    public function find(string $id): ?array
    {
        $this->permission();

        return ($this->factory)()->find(get_current_blog_id(), $id);
    }

    /**
     * @param array<string, mixed> $input
     * @return Summary
     */
    public function save(string $method, string $nonce, array $input): array
    {
        (new AdminActionGuard())->authorize($method,
            static fn(): bool => current_user_can('manage_options'),
            static fn(): bool => strlen($nonce) <= 128 && in_array(wp_verify_nonce($nonce, self::ACTION), [1, 2], true)
        );

        $this->permission();

        $id = $this->text($input, 'id', 36);
        $revision = $this->text($input, 'revision', 16);
        $enabled = $this->text($input, 'enabled', 1);

        if (preg_match('/^(?:0|[1-9][0-9]{0,15})$/D', $revision) !== 1 || !in_array($enabled, ['0', '1'], true)) {
            throw new InvalidArgumentException('CONNECTION_INPUT_INVALID');
        }

        $connector = array_key_exists('connector', $input) ? $this->text($input, 'connector', 16) : null;
        
        if ($connector !== null && !in_array($connector, ['data_api', 'odata', 'odbc'], true)) {
            throw new InvalidArgumentException('CONNECTION_INPUT_INVALID');
        }

        $networkAddresses = null;

        if (array_key_exists('network_addresses', $input)) {
            $networkText = $this->text($input, 'network_addresses', 1024);
            $networkAddresses = preg_split('/[\s,]+/', trim($networkText), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }

        if ($connector === 'odbc') {
            $networkAddresses = [];
        }

        $endpoint = $connector === 'odbc' ? (new OdbcSettings($this->text($input, 'dsn', 128), $this->text($input, 'database', 255)))->toJson() : $this->text($input, 'base_url', 2048);

        return ($this->factory)()->save(get_current_blog_id(), $id === '' ? null : $id, (int) $revision, $this->text($input, 'name', 120), $endpoint, $enabled === '1', $this->text($input, 'secret_action', 7),
            $this->text($input, 'username', 512), $this->text($input, 'password', 4096), $connector, $networkAddresses);
    }

    /**
     * @param array<string, mixed> $input
     * @return Result
     */
    public function test(string $method, string $nonce, array $input): array
    {
        (new AdminActionGuard())->authorize($method,
            static fn(): bool => current_user_can('manage_options'),
            static fn(): bool => strlen($nonce) <= 128 && in_array(wp_verify_nonce($nonce, self::TEST_ACTION), [1, 2], true)
        );

        $this->permission();

        $id = $this->text($input, 'id', 36);
        $revision = $this->text($input, 'revision', 16);
        $database = $this->text($input, 'database', 255);

        if (!CanonicalFormRecord::isUuid($id) || preg_match('/^[1-9][0-9]{0,15}$/D', $revision) !== 1 || (int) $revision > 9007199254740991) {
            throw new InvalidArgumentException('CONNECTION_INPUT_INVALID');
        }

        $store = ($this->factory)();
        $result = ($this->probeFactory)($store)->test(get_current_blog_id(), $id, (int) $revision, $database);
        $current = $store->find(get_current_blog_id(), $id);

        if ($current === null || !$current['enabled'] || $current['revision'] !== (int) $revision) {
            throw new ContractViolation('CONNECTION_CHANGED');
        }

        return $result;
    }

    private function permission(): void
    {
        if (!current_user_can('manage_options')) {
            throw new RuntimeException('FORBIDDEN', 403);
        }

        if (is_multisite()) {
            throw new RuntimeException('CONNECTION_MULTISITE_UNSUPPORTED');
        }
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $key, int $max): string
    {
        $value = $input[$key] ?? '';

        if (!is_string($value) || strlen($value) > $max) {
            throw new InvalidArgumentException('CONNECTION_INPUT_INVALID');
        }

        return $value;
    }
}