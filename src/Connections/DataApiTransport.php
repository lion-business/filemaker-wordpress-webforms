<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Response array{
 *   status: int,
 *   headers: array<string, string>,
 *   body: string
 * }
 */
final class DataApiTransport
{
    public const MAX_REQUEST_BYTES = 1048576;
    public const MAX_RESPONSE_BYTES = 1048576;
    public const MAX_HEADER_BYTES = 32768;
    public const MAX_SCRIPT_PARAMETER_BYTES = 2048;
    private readonly ConnectionNetworkPolicy $policy;
    /** @var Closure(string): list<string> */
    private readonly Closure $resolver;
    /** @var Closure(array<int, mixed>): array{ok: bool, status: int, ip: string} */
    private readonly Closure $executor;

    /**
     * @param (Closure(string): list<string>)|null $resolver
     * @param (Closure(array<int, mixed>): array{ok: bool, status: int, ip: string})|null $executor
     */
    public function __construct(?ConnectionNetworkPolicy $policy = null, ?Closure $resolver = null, ?Closure $executor = null, private readonly string $protocol = 'data_api') 
    {
        if (!in_array($this->protocol, ['data_api', 'odata'], true)) {
            throw new InvalidArgumentException('CONNECTION_PROTOCOL_INVALID');
        }

        if (!function_exists('curl_init') || !defined('CURLOPT_CONNECT_TO')) {
            throw new RuntimeException('CONNECTION_CURL_UNAVAILABLE');
        }

        $this->policy = $policy ?? ConnectionNetworkPolicy::fromDeployment();
        $this->resolver = $resolver ?? $this->resolve(...);
        $this->executor = $executor ?? $this->execute(...);
    }

    /** 
     * @return Response 
     * @param array<array-key, mixed> $query
     * */
    public function request(string $connectionId, string $baseUrl, string $method, string $path, string $authorization, string $body = '', array $query = [], ?Closure $onTransmit = null): array 
    {
        $this->validateRequest($method, $path, $authorization, $body, $query);
        $xmlMetadata = $this->protocol === 'odata' && $method === 'GET' && str_ends_with($path, '/%24metadata');
        $destination = $this->policy->destination($connectionId, $baseUrl);
        $requestUrl = $destination['origin'].$path;

        if ($query !== []) {
            $requestUrl .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        if (strlen($requestUrl) > 8192) {
            throw new InvalidArgumentException('CONNECTION_REQUEST_INVALID');
        }

        try {
            $addresses = ($this->resolver)(trim($destination['host'], '[]'));
        } catch (Throwable) {
            throw new RuntimeException('CONNECTION_DNS_FAILED');
        }

        $target = $this->policy->authorize($connectionId, $baseUrl, $addresses);
        $ip = $target['addresses'][0];

        foreach ($target['addresses'] as $address) {
            if (!str_contains($address, ':')) {
                $ip = $address;
                break;
            }
        }

        $connectHost = str_contains($ip, ':') ? '['.$ip.']' : $ip;
        $headers = [];
        $responseBody = '';
        $headerBytes = 0;
        $responseStatus = 0;
        $failure = null;
        $headerCallback = static function(mixed $handle, string $line) use(&$headers, &$headerBytes, &$responseStatus, &$failure): int {
            $length = strlen($line);
            $headerBytes += $length;

            if ($headerBytes > self::MAX_HEADER_BYTES) {
                $failure = 'CONNECTION_RESPONSE_HEADERS_TOO_LARGE';
                return 0;
            }

            if (str_starts_with($line, 'HTTP/')) {
                if (preg_match('~^HTTP/[0-9.]+ ([1-5][0-9]{2})(?:[ \t][^\r\n]*)?\r\n$~D', $line, $matches) !== 1) {
                    $failure = 'CONNECTION_RESPONSE_INVALID';
                    return 0;
                }

                $responseStatus = (int) $matches[1];
                $headers = [];

                if ($responseStatus >= 300 && $responseStatus < 400) {
                    $failure = 'CONNECTION_REDIRECT_DENIED';
                    return 0;
                }

                return $length;
            }

            if ($line === "\r\n") {
                return $length;
            }

            $separator = strpos($line, ':');

            if ($separator === false) {
                $failure = 'CONNECTION_RESPONSE_INVALID';
                return 0;
            }

            $name = strtolower(substr($line, 0, $separator));
            $value = trim(substr($line, $separator + 1));

            if (preg_match('/^[a-z0-9!#$%&\'*+.^_`|~-]+$/D', $name) !== 1 || preg_match('/[\x00-\x08\x0a-\x1f\x7f]/', $value) !== 0) {
                $failure = 'CONNECTION_RESPONSE_INVALID';
                return 0;
            }

            // Retain only protocol headers required by the Data API client.
            if (in_array($name, ['content-type', 'content-length', 'content-encoding', 'x-fm-data-access-token'], true)) {
                if (isset($headers[$name])) {
                    $failure = 'CONNECTION_RESPONSE_INVALID';
                    return 0;
                }

                $headers[$name] = $value;
            }

            if ($name === 'content-encoding' && strtolower($value) !== 'identity') {
                $failure = 'CONNECTION_RESPONSE_INVALID';
                return 0;
            }

            return $length;
        };

        $bodyCallback = static function(mixed $handle, string $chunk) use(&$responseBody, &$failure): int {
            $length = strlen($chunk);

            if ($length > self::MAX_RESPONSE_BYTES - strlen($responseBody)) {
                $failure = 'CONNECTION_RESPONSE_TOO_LARGE';
                return 0;
            }

            $responseBody .= $chunk;

            return $length;
        };

        $options = [
            CURLOPT_URL => $requestUrl,
            CURLOPT_CUSTOMREQUEST => $method, 
            CURLOPT_CONNECT_TO => ["{$target['host']}:{$target['port']}:{$connectHost}:{$target['port']}"],
            CURLOPT_PROXY => '',
            CURLOPT_NOPROXY => '*',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_CONNECTTIMEOUT_MS => 5000,
            CURLOPT_TIMEOUT_MS => 15000,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_FORBID_REUSE => true,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_HEADER => false,
            CURLOPT_HEADERFUNCTION => $headerCallback,
            CURLOPT_WRITEFUNCTION => $bodyCallback,
            CURLOPT_HTTPHEADER => [
                'Authorization: '.$authorization, 
                'Accept: '.($xmlMetadata ? 'application/xml' : 'application/json'), 
                'Content-Type: application/json', 'Accept-Encoding: identity', 
                'Connection: close',
                'Expect:',
                ...($this->protocol === 'odata' && $method === 'POST' ? ['Prefer: return=representation, fmodata.include-specialcolumns'] : [])
            ],
            CURLOPT_USERAGENT => 'FileMakerForms/1'
        ];

        if ($method === 'POST' || $method === 'PATCH') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        if (defined('FILEMAKER_FORMS_CA_BUNDLE')) {
            $configured = constant('FILEMAKER_FORMS_CA_BUNDLE');

            if (!is_string($configured) || !is_file($configured) || !is_readable($configured)) {
                throw new RuntimeException('CONNECTION_CA_BUNDLE_INVALID');
            }

            $options[CURLOPT_CAINFO] = $configured;
        }
       
        // All local validation, DNS and network-policy checks have completed.
        // Any failure after this point may have occurred after transmission.
        $onTransmit?->__invoke();

        try {
            $result = ($this->executor)($options);
        } catch (Throwable) {
            throw new RuntimeException('CONNECTION_TRANSPORT_FAILED');
        }

        if ($failure !== null) {
            throw new RuntimeException($failure);
        }

        if (!$result['ok']) {
            throw new RuntimeException('CONNECTION_TRANSPORT_FAILED');
        }

        $peer = inet_pton($result['ip']);
        $expectedPeer = inet_pton($ip);

        if ($peer === false || $expectedPeer === false || $peer !== $expectedPeer) {
            throw new RuntimeException('CONNECTION_PEER_MISMATCH');
        }

        $status = $result['status'];

        if ($status >= 300 && $status < 400) {
            throw new RuntimeException('CONNECTION_REDIRECT_DENIED');
        }

        if ($status < 200 || $status > 599 || $responseStatus !== $status) {
            throw new RuntimeException('CONNECTION_RESPONSE_INVALID');
        }

        if ($status < 300 && $status !== 204) {
            $type = strtolower(trim(explode(';', $headers['content-type'] ?? '', 2)[0]));

            if ($xmlMetadata) {
                if (!in_array($type, ['application/xml', 'text/xml'], true) || trim($responseBody) === '') {
                    throw new RuntimeException('CONNECTION_RESPONSE_INVALID');
                }
            } else {
                try {
                    $document = json_decode($responseBody, false, 64, JSON_THROW_ON_ERROR);

                } catch (Throwable) {
                    throw new RuntimeException('CONNECTION_RESPONSE_INVALID');
                    
                }

                if ($type !== 'application/json' || !$document instanceof stdClass) {
                    throw new RuntimeException('CONNECTION_RESPONSE_INVALID');
                }
            }
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $responseBody];
    }

    /** @param array<array-key, mixed> $query */
    private function validateRequest(string $method, string $path, string $authorization, string $body, array $query): void 
    {
        $validPath = $this->protocol === 'data_api' ? preg_match('#^/fmi/data/v2/(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2}|/)+$#D', $path) === 1 
            : preg_match('#^/fmi/odata/v4(?:/(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2})+){0,2}$#D', $path) === 1;
        $validMethod = $this->protocol === 'data_api' ? in_array($method, ['GET', 'POST', 'PATCH', 'DELETE'], true) : in_array($method, ['GET', 'POST'], true);
        $validAuthorization = $this->protocol === 'data_api' ? preg_match('#^(?:Basic [A-Za-z0-9+/]+={0,2}|Bearer [A-Za-z0-9._~+/=-]+)$#D', $authorization) === 1 
            : preg_match('#^Basic [A-Za-z0-9+/]+={0,2}$#D', $authorization) === 1;

        if (!$validPath || !$validMethod || !$validAuthorization || strlen($path) > 8192 || strlen($authorization) > 8192 || strlen($body) > self::MAX_REQUEST_BYTES  
            || (in_array($method, ['GET', 'DELETE'], true) && $body !== '')) {
            throw new InvalidArgumentException('CONNECTION_REQUEST_INVALID');
        }

        foreach (explode('/', $path) as $segment) {
            $decoded = rawurldecode($segment);

            if (in_array($decoded, ['.', '..'], true) || str_contains($decoded, '/') || str_contains($decoded, '\\') || preg_match('/[\x00-\x1f\x7f]/', $decoded) !== 0) {
                throw new InvalidArgumentException('CONNECTION_REQUEST_INVALID');
            }
        }

        if ($this->protocol === 'odata') {
            if ($query !== [] || ($method === 'POST' && preg_match('#^/fmi/odata/v4/[^/]+/[^/]+$#D', $path) !== 1)) {
                throw new InvalidArgumentException('CONNECTION_REQUEST_INVALID');
            }

            return;
        }

        if ($query !== []) {
            $parameter = $query['script.param'] ?? null;

            if ($method !== 'GET' || array_keys($query) !== ['script.param'] || !is_string($parameter) || strlen($parameter) > self::MAX_SCRIPT_PARAMETER_BYTES || preg_match('//u', $parameter) !== 1
                || str_contains($parameter, "\0") || preg_match('#^/fmi/data/v2/databases/[^/]+/layouts/[^/]+/script/[^/]+$#D', $path) !== 1) {
                throw new InvalidArgumentException('CONNECTION_REQUEST_INVALID');
            }
        }
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $seen = [];

        for ($depth = 0; $depth < 8; $depth++) {
            $host = strtolower(rtrim($host, '.'));

            if (isset($seen[$host]) || strlen($host) > 253 || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                throw new RuntimeException('CONNECTION_DNS_FAILED');
            }

            $seen[$host] = true;
            $records = @dns_get_record($host, DNS_A | DNS_AAAA | DNS_CNAME);

            if ($records === false || count($records) > 64) {
                throw new RuntimeException('CONNECTION_DNS_FAILED');
            }

            $addresses = [];
            $aliases = [];

            foreach ($records as $record) {
                if (is_string($record['ip'] ?? null)) {
                    $addresses[] = $record['ip'];
                }

                if (is_string($record['ipv6'] ?? null)) {
                    $addresses[] = $record['ipv6'];
                }

                if (($record['type'] ?? null) === 'CNAME' && is_string($record['target'] ?? null)) {
                    $aliases[] = $record['target'];
                }
            }

            if ($addresses !== []) {
                return array_values(array_unique($addresses));
            }

            $aliases = array_values(array_unique($aliases));

            if (count($aliases) !== 1) {
                throw new RuntimeException('CONNECTION_DNS_FAILED');
            }

            $host = $aliases[0];
        }

        throw new RuntimeException('CONNECTION_DNS_FAILED');
    }

    /**
     * @param array<int, mixed> $options
     * @return array{ok: bool, status: int, ip: string}
     */
    private function execute(array $options): array
    {
        $handle = curl_init();

        if ($handle === false) {
            throw new RuntimeException('CONNECTION_CURL_UNAVAILABLE');
        }

        try {
            if (!curl_setopt_array($handle, $options)) {
                throw new RuntimeException('CONNECTION_TRANSPORT_FAILED');
            }

            $ok = curl_exec($handle) !== false;

            return ['ok' => $ok, 'status' => (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE), 'ip' => (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP)];
        } finally {
            unset($handle);
        }
    }
}