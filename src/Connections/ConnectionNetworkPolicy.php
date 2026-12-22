<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

final class ConnectionNetworkPolicy
{
    private const MAX_ADDRESSES = 16;
    private const RESTRICTED_IPV4 = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16',
        '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'];
    private const PRIVATE_NETWORKS = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7'];

    /**
     * @var array<string, array{origin: string, addresses: list<string>}>
     */
    private readonly array $allowlist;

    /**
     * @param array<array-key, mixed> $allowlist
     * @param (Closure(string): ?array{origin: string, addresses: list<string>})|null $savedRules
    */
    public function __construct(array $allowlist = [], private readonly ?Closure $savedRules = null)
    {
        $validated = [];

        if (count($allowlist) > 200) {
            throw new InvalidArgumentException('CONNECTION_NETWORK_CONFIGURATION_INVALID');
        }

        foreach ($allowlist as $id => $rule) {
            if (!is_string($id) || !CanonicalFormRecord::isUuid($id) || !is_array($rule) || count($rule) !== 2 || !is_string($rule['origin'] ?? null) || !is_array($rule['addresses'] ?? null)) {
                throw new InvalidArgumentException('CONNECTION_NETWORK_CONFIGURATION_INVALID');
            }

            $origin = $this->origin($rule['origin']);
            $addresses = $this->addresses($rule['addresses']);

            foreach ($addresses as $address) {
                if (!$this->publicAddress($address) && !$this->privateAddress($address)) {
                    throw new InvalidArgumentException('CONNECTION_NETWORK_CONFIGURATION_INVALID');
                }
            }

            $validated[$id] = ['origin' => $origin['origin'], 'addresses' => $addresses];
        }

        $this->allowlist = $validated;
    }

    public static function fromDeployment(?ConnectionStore $store = null): self
    {
        $rules = defined('FILEMAKER_FORMS_NETWORK_ALLOWLIST') ? constant('FILEMAKER_FORMS_NETWORK_ALLOWLIST') : [];

        if (!is_array($rules)) {
            throw new RuntimeException('CONNECTION_NETWORK_CONFIGURATION_INVALID');
        }

        /** @var Closure(string): ?array{origin: string, addresses: list<string>} $read */
        $read = static function(string $id) use ($store) {
            $db = null;

            try {
                $source = $store;

                if ($source === null) {
                    global $wpdb;

                    $db = new CatalogueConnection();
                    $source = new ConnectionStore($db, $wpdb->prefix);
                }

                $connection = $source->find(get_current_blog_id(), $id);

                if ($connection === null || $connection['network_addresses'] === []) {
                    return null;
                }

                return self::normalizeRule($id, $connection['base_url'], $connection['network_addresses']);

            } finally {
                $db?->close();

            }
        };

        return new self($rules, $read);
    }

    /**
     * @param array<array-key, mixed> $resolvedAddresses
     * @return array{
     *   origin: string,
     *   host: string,
     *   port: int,
     *   addresses: list<string>
     * }
     */
    public function authorize(string $connectionId, string $baseUrl, array $resolvedAddresses): array 
    {
        if (!CanonicalFormRecord::isUuid($connectionId)) {
            throw new InvalidArgumentException('CONNECTION_NETWORK_SCOPE_INVALID');
        }

        $target = $this->origin($baseUrl);
        $addresses = $this->addresses($resolvedAddresses);
        $rule = $this->effectiveRule($connectionId);

        if ($rule !== null) {
            if ($rule['origin'] !== $target['origin']) {
                throw new RuntimeException('CONNECTION_NETWORK_DENIED');
            }

            foreach ($addresses as $address) {
                if (!in_array($address, $rule['addresses'], true)) {
                    throw new RuntimeException('CONNECTION_NETWORK_DENIED');
                }
            }
        } else {
            if ($target['port'] !== 443) {
                throw new RuntimeException('CONNECTION_NETWORK_DENIED');
            }

            foreach ($addresses as $address) {
                if (!$this->publicAddress($address)) {
                    throw new RuntimeException('CONNECTION_NETWORK_DENIED');
                }
            }
        }

        $literal = trim($target['host'], '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $literal = $this->address($literal);

            if ($addresses !== [$literal]) {
                throw new RuntimeException('CONNECTION_NETWORK_DENIED');
            }
        }

        return ['origin' => $target['origin'], 'host' => $target['host'], 'port' => $target['port'], 'addresses' => $addresses];
    }

    /** @return array{origin: string, host: string, port: int} */
    public function destination(string $connectionId, string $baseUrl): array
    {
        if (!CanonicalFormRecord::isUuid($connectionId)) {
            throw new InvalidArgumentException('CONNECTION_NETWORK_SCOPE_INVALID');
        }

        $target = $this->origin($baseUrl);
        $rule = $this->effectiveRule($connectionId);

        if (($rule !== null && $rule['origin'] !== $target['origin']) || ($rule === null && $target['port'] !== 443)) {
            throw new RuntimeException('CONNECTION_NETWORK_DENIED');
        }

        return $target;
    }

    /** @return array{origin: string, host: string, port: int} */
    private function origin(string $url): array
    {
        if (strlen($url) > 2048 || preg_match('~^https://(?:[A-Za-z0-9.-]+|\[[0-9A-Fa-f:]+\])(?::[1-9][0-9]{0,4})?/?$~D', $url) !== 1) {
            throw new InvalidArgumentException('CONNECTION_URL_INVALID');
        }

        $parts = parse_url($url);

        if ($parts === false || !isset($parts['host']) || str_ends_with($parts['host'], '.')) {
            throw new InvalidArgumentException('CONNECTION_URL_INVALID');
        }

        $host = strtolower($parts['host']);
        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $literal = $this->address($literal);
            $host = str_contains($literal, ':') ? '['.$literal.']' : $literal;
        } elseif (str_contains($host, ':') || preg_match('/^[0-9.]+$/D', $host) === 1 || preg_match('/^0x[0-9a-f]+$/iD', $host) === 1 || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
            throw new InvalidArgumentException('CONNECTION_URL_INVALID');
        }

        $port = $parts['port'] ?? 443;

        return ['origin' => 'https://'.$host.($port === 443 ? '' : ':'.$port), 'host' => $host, 'port' => $port];
    }

    /**
     * @param array<array-key, mixed> $addresses
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        if (!array_is_list($addresses) || $addresses === [] || count($addresses) > self::MAX_ADDRESSES) {
            throw new InvalidArgumentException('CONNECTION_DNS_RESULT_INVALID');
        }

        $normalized = [];

        foreach ($addresses as $address) {
            if (!is_string($address)) {
                throw new InvalidArgumentException('CONNECTION_DNS_RESULT_INVALID');
            }

            $normalized[] = $this->address($address);
        }

        $normalized = array_values(array_unique($normalized));
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    private function address(string $address): string
    {
        if (strlen($address) > 45 || filter_var($address, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('CONNECTION_ADDRESS_INVALID');
        }

        $packed = inet_pton($address);

        if ($packed === false) {
            throw new InvalidArgumentException('CONNECTION_ADDRESS_INVALID');
        }

        $normalized = inet_ntop($packed);

        if ($normalized === false) {
            throw new InvalidArgumentException('CONNECTION_ADDRESS_INVALID');
        }

        return $normalized;
    }

    private function publicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            foreach (self::RESTRICTED_IPV4 as $network) {
                if ($this->within($address, $network)) {
                    return false;
                }
            }

            return true;
        }

        return $this->within($address, '2000::/3') && !$this->within($address, '2001::/23') && !$this->within($address, '2001:db8::/32') && !$this->within($address, '2002::/16') && !$this->within($address, '3fff::/20');
    }

    private function privateAddress(string $address): bool
    {
        foreach (self::PRIVATE_NETWORKS as $network) {
            if ($this->within($address, $network)) {
                return true;
            }
        }

        return false;
    }

    private function within(string $address, string $network): bool
    {
        [$networkAddress, $prefix] = explode('/', $network);
        $packedAddress = inet_pton($address);
        $packedNetwork = inet_pton($networkAddress);

        if ($packedAddress === false || $packedNetwork === false || strlen($packedAddress) !== strlen($packedNetwork)) {
            return false;
        }

        $bits = (int) $prefix;
        $bytes = intdiv($bits, 8);
        $remaining = $bits % 8;

        if (substr($packedAddress, 0, $bytes) !== substr($packedNetwork, 0, $bytes)) {
            return false;
        }

        if ($remaining === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remaining)) & 0xff;

        return (ord($packedAddress[$bytes]) & $mask) === (ord($packedNetwork[$bytes]) & $mask);
    }

        /**
     * @param array<array-key, mixed> $addresses
     * @return array{origin: string, addresses: list<string>}
     */
    public static function normalizeRule(string $id, string $origin, array $addresses): array 
    {
        $policy = new self([$id => ['origin' => $origin, 'addresses' => $addresses]]);

        return $policy->allowlist[$id];
    }

    /** @return array{origin: string, addresses: list<string>}|null */
    private function effectiveRule(string $id): ?array
    {
        $deployment = $this->allowlist[$id] ?? null;
        $saved = $this->savedRules === null ? null : ($this->savedRules)($id);

        if ($saved === null) {
            return $deployment;
        }

        $saved = self::normalizeRule($id, $saved['origin'], $saved['addresses']);

        if ($deployment === null) {
            return $saved;
        }

        if ($deployment['origin'] !== $saved['origin']) {
            throw new RuntimeException('CONNECTION_NETWORK_DENIED');
        }

        $addresses = array_values(array_intersect($deployment['addresses'], $saved['addresses']));

        if ($addresses === []) {
            throw new RuntimeException('CONNECTION_NETWORK_DENIED');
        }

        return ['origin' => $deployment['origin'], 'addresses' => $addresses];
    }
}