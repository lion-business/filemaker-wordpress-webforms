<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Summary array{
 *   id: string,
 *   name: string,
 *   base_url: string,
 *   connector: string,
 *   auth_mode: string,
 *   enabled: bool,
 *   revision: int,
 *   has_credentials: bool,
 *   network_addresses: list<string>
 * }
 */
final class ConnectionStore
{
        private const SUMMARY_COLUMNS = "id,name,base_url,connector,auth_mode,enabled,revision,network_addresses, CASE WHEN secret_box='' THEN 0 ELSE 1 END AS has_credentials";

    /** @var Closure(): ConnectionSecretCipher */
    private readonly Closure $cipher;

    /** @param (Closure(): ConnectionSecretCipher)|null $cipher */
    public function __construct(private readonly CatalogueConnection $db, private readonly string $prefix, ?Closure $cipher = null) 
    {
        ConnectionSchema::table($prefix);
        $this->cipher = $cipher ?? static fn(): ConnectionSecretCipher => ConnectionSecretCipher::fromWordPress();
    }

    /** @return Summary|null */
    public function find(int $siteId, string $id): ?array
    {
        $this->scope($siteId, $id);
        ConnectionSchema::verify($this->db, $this->prefix);
        $table = ConnectionSchema::table($this->prefix);

        $rows = $this->db->rows($this->db->sql("SELECT ".self::SUMMARY_COLUMNS." FROM `{$table}` WHERE site_id=%d AND id=%s", $siteId, $id));

        return $rows === [] ? null : $this->summary($rows[0]);
    }

    /** @return array{items: list<Summary>, next: ?string} */
    public function page(int $siteId, ?string $after = null): array
    {
        $this->scope($siteId, $after);
        ConnectionSchema::verify($this->db, $this->prefix);

        $table = ConnectionSchema::table($this->prefix);
        $rows = $this->db->rows($this->db->sql("SELECT ".self::SUMMARY_COLUMNS." FROM `{$table}` WHERE site_id=%d AND id>%s ORDER BY id LIMIT 26", $siteId, $after ?? ''));
        $items = [];
        $last = null;

        foreach (array_slice($rows, 0, 25) as $row) {
            $item = $this->summary($row);
            $items[] = $item;
            $last = $item['id'];
        }

        return ['items' => $items, 'next' => count($rows) > 25 ? $last : null];
    }

    /** @return Summary */
        /**
     * @param list<string>|null $networkAddresses
     * @return Summary
     */
    public function save(int $siteId, ?string $id, int $expectedRevision, string $name, string $baseUrl, bool $enabled, string $secretAction, string $username = '', string $password = '', ?string $connector = null,
        ?array $networkAddresses = null): array
    {
        if ($connector !== null && !in_array($connector, ['data_api', 'odata', 'odbc'], true)) {
            throw new InvalidArgumentException('CONNECTION_CONFIGURATION_INVALID');
        }

        $this->scope($siteId, $id);
        $name = trim($name);
        $baseUrl = $this->origin($baseUrl);

        ConnectionSchema::verify($this->db, $this->prefix);
        $table = ConnectionSchema::table($this->prefix);

        return $this->db->atomic(function() use($siteId, $id, $expectedRevision, $name, $baseUrl, $enabled, $secretAction, $username, $password, $connector, $table, $networkAddresses): array {
            $before = null;

            if ($id !== null) {
                $rows = $this->db->rows($this->db->sql("SELECT secret_box,".self::SUMMARY_COLUMNS." FROM `{$table}` WHERE site_id=%d AND id=%s FOR UPDATE", $siteId, $id));

                if ($rows === []) {
                    throw new ContractViolation('CONNECTION_UNAVAILABLE');
                }

                $before = $rows[0];
                $current = $this->summary($before);

                if ($current['revision'] !== $expectedRevision) {
                    throw new ContractViolation('CONNECTION_CHANGED');
                }
            }

            $selectedConnector = $connector ?? ($before === null ? 'data_api' : (string) $before['connector']);

            if (str_starts_with($baseUrl, '{') !== ($selectedConnector === 'odbc')) {
                throw new InvalidArgumentException('CONNECTION_CONFIGURATION_INVALID');
            }

            $connectionId = $id ?? wp_generate_uuid4();
            $this->scope($siteId, $connectionId);

            $addresses = $networkAddresses ?? ($before === null || $before['base_url'] !== $baseUrl ? [] : $this->summary($before)['network_addresses']);

            if ($selectedConnector === 'odbc' && $addresses !== []) {
                throw new InvalidArgumentException('CONNECTION_NETWORK_CONFIGURATION_INVALID');
            }

            if ($addresses !== []) {
                $addresses = ConnectionNetworkPolicy::normalizeRule($connectionId, $baseUrl, $addresses)['addresses'];
            }

            $networkJson = json_encode($addresses, JSON_THROW_ON_ERROR);

            if ($before !== null && $before['connector'] !== $selectedConnector) {
                (new ConnectionDependencies($this->db, $this->prefix))->assertCanChange($siteId, $connectionId);
            }

            $revision = $expectedRevision + 1;
            $secret = '';

            if ($secretAction === 'replace') {
                $secret = ($this->cipher)()->encrypt($siteId, $connectionId, $revision, $username, $password);

            } elseif ($secretAction === 'keep' && $before !== null) {
                $oldSecret = (string) $before['secret_box'];

                if ($oldSecret !== '') {
                    if ((string) $before['base_url'] !== $baseUrl || $before['connector'] !== $selectedConnector) {
                        throw new ContractViolation('CONNECTION_CREDENTIAL_REVIEW_REQUIRED');
                    }

                    $cipher = ($this->cipher)();
                    $credentials = $cipher->decrypt($siteId, $connectionId, $expectedRevision, $oldSecret);
                    $secret = $cipher->encrypt($siteId, $connectionId, $revision, $credentials['username'], $credentials['password']);
                }
            }

            if ($enabled && $secret === '') {
                throw new ContractViolation('CONNECTION_CREDENTIALS_REQUIRED');
            }

            if ($id === null) {
                $changed = $this->db->run($this->db->sql("INSERT INTO `{$table}` (site_id,id,name,base_url,connector,auth_mode,enabled,revision,secret_box,network_addresses) VALUES (%d,%s,%s,%s,%s,'basic',%d,%d,%s,%s)",
                    $siteId, $connectionId, $name, $baseUrl, $selectedConnector, (int) $enabled, $revision, $secret, $networkJson));
            } else {
                $changed = $this->db->run($this->db->sql("UPDATE `{$table}` SET name=%s,base_url=%s,connector=%s,enabled=%d,revision=%d,secret_box=%s,network_addresses=%s WHERE site_id=%d AND id=%s AND revision=%d",
                    $name, $baseUrl, $selectedConnector, (int) $enabled, $revision, $secret, $networkJson, $siteId, $connectionId, $expectedRevision));
            }

            if ($changed !== 1) {
                throw new RuntimeException('CONNECTION_SAVE_UNCONFIRMED');
            }

            return ['id' => $connectionId, 'name' => $name, 'base_url' => $baseUrl, 'connector' => $selectedConnector, 'auth_mode' => 'basic', 'enabled' => $enabled, 'revision' => $revision,
                'has_credentials' => $secret !== '', 'network_addresses' => $addresses];
        });
    }

    /** @return array{base_url: string, username: string, password: string} */
    public function runtime(int $siteId, string $id, int $expectedRevision, string $expectedConnector = 'data_api'): array 
    {
        $this->scope($siteId, $id);

        if ($expectedRevision < 1 || $expectedRevision > 9007199254740991) {
            throw new InvalidArgumentException('CONNECTION_REVISION_INVALID');
        }

        if (!in_array($expectedConnector, ['data_api', 'odata', 'odbc'], true)) {
            throw new InvalidArgumentException('CONNECTION_CONNECTOR_INVALID');
        }

        ConnectionSchema::verify($this->db, $this->prefix);
        $table = ConnectionSchema::table($this->prefix);
        $rows = $this->db->rows($this->db->sql("SELECT secret_box,".self::SUMMARY_COLUMNS." FROM `{$table}` WHERE site_id=%d AND id=%s", $siteId, $id));

        if ($rows === []) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        $current = $this->summary($rows[0]);

        if ($current['revision'] !== $expectedRevision) {
            throw new ContractViolation('CONNECTION_CHANGED');
        }

        if ($current['connector'] !== $expectedConnector) {
            throw new ContractViolation('CONNECTION_CONNECTOR_MISMATCH');
        }

        if (!$current['enabled'] || !$current['has_credentials']) {
            throw new ContractViolation('CONNECTION_UNAVAILABLE');
        }

        $credentials = ($this->cipher)()->decrypt($siteId, $id, $expectedRevision, (string) $rows[0]['secret_box']);

        if ($expectedConnector === 'odbc') {
            OdbcSettings::fromJson($current['base_url']);
        }

        return ['base_url' => $current['base_url'], 'username' => $credentials['username'], 'password' => $credentials['password']];
    }

    private function scope(int $siteId, ?string $id): void
    {
        if ($siteId < 1 || ($id !== null && !CanonicalFormRecord::isUuid($id))) {
            throw new InvalidArgumentException('CONNECTION_SCOPE_INVALID');
        }
    }

    private function origin(string $url, bool $allowLegacyOdbc = false): string
    {
        if (str_starts_with($url, '{')) {
            return OdbcSettings::fromJson($url)->toJson();
        }

        if ($allowLegacyOdbc && preg_match('~^odbc://[a-z][a-z0-9_-]{0,63}$~D', $url) === 1) {
            return $url;
        }
        if (strlen($url) > 2048 || preg_match('~^https://(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])(?::[0-9]{1,5})?/?$~D', $url) !== 1) {
            throw new InvalidArgumentException('CONNECTION_URL_INVALID');
        }

        $parts = parse_url($url);

        if ($parts === false || !isset($parts['host']) || str_ends_with($parts['host'], '.')) {
            throw new InvalidArgumentException('CONNECTION_URL_INVALID');
        }

        $host = strtolower($parts['host']);
        $ip = trim($host, '[]');

        if (filter_var($ip, FILTER_VALIDATE_IP) === false && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new InvalidArgumentException('CONNECTION_URL_INVALID');
        }

        $port = $parts['port'] ?? 443;

        if ($port < 1) {
            throw new InvalidArgumentException('CONNECTION_URL_INVALID');
        }

        return "https://$host".($port === 443 ? '' : ":$port");
    }

    /**
     * @param array<string, mixed> $row
     * @return Summary
    */
    private function summary(array $row): array
    {
        $revision = (string) $row['revision'];

        if (!CanonicalFormRecord::isUuid((string) $row['id']) || !in_array($row['connector'], ['data_api', 'odata', 'odbc'], true) || $row['auth_mode'] !== 'basic' || preg_match('/^[1-9][0-9]{0,15}$/D', $revision) !== 1
            || (int) $revision > 9007199254740991 || !in_array((string) $row['enabled'], ['0', '1'], true) || !in_array((string) $row['has_credentials'], ['0', '1'], true)) {
            throw new RuntimeException('CONNECTION_STORED_CONFIGURATION_INVALID');
        }

        $endpoint = $this->origin((string) $row['base_url'], true);
        $isOdbcEndpoint = str_starts_with($endpoint, '{') || str_starts_with($endpoint, 'odbc://');

        if ($isOdbcEndpoint !== ($row['connector'] === 'odbc')) {
            throw new RuntimeException('CONNECTION_STORED_CONFIGURATION_INVALID');
        }

        $addresses = json_decode((string) $row['network_addresses'], true, 8, JSON_THROW_ON_ERROR);

        if (!is_array($addresses) || !array_is_list($addresses) || ($isOdbcEndpoint && $addresses !== [])) {
            throw new RuntimeException('CONNECTION_STORED_CONFIGURATION_INVALID');
        }

        if ($addresses !== []) {
            $addresses = ConnectionNetworkPolicy::normalizeRule((string) $row['id'], $endpoint, $addresses)['addresses'];
        }

        return [
            'id' => (string) $row['id'], 
            'name' => (string) $row['name'], 
            'base_url' => $endpoint,
            'connector' => (string) $row['connector'], 
            'auth_mode' => 'basic',
            'enabled' => (string) $row['enabled'] === '1', 
            'revision' => (int) $revision, 
            'has_credentials' => (string) $row['has_credentials'] === '1',
            'network_addresses' => $addresses
        ];
    }
}