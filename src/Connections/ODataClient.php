<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use Closure;
use FileMakerForms\Contracts\StrictJsonDecoder;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

/**
 * @phpstan-import-type Response from DataApiTransport
 */
final class ODataClient
{
    public function __construct(private readonly DataApiTransport $transport) 
    {}

    /** @return list<string> */
    public function files(string $connectionId, string $baseUrl, string $username, string $password): array 
    {
        return $this->names($this->send($connectionId, $baseUrl, $username, $password, 'GET', '/fmi/odata/v4'));
    }

    /** @return list<string> */
    public function tables(string $connectionId, string $baseUrl, string $username, string $password, string $database): array 
    {
        return $this->names($this->send($connectionId, $baseUrl, $username, $password, 'GET', '/fmi/odata/v4/'.$this->segment($database)));
    }

    public function metadata(string $connectionId, string $baseUrl, string $username, string $password, string $database): string 
    {
        $reply = $this->send($connectionId, $baseUrl, $username, $password, 'GET', '/fmi/odata/v4/'.$this->segment($database).'/%24metadata');

        $this->requireSuccess($reply);

        return $reply['body'];
    }

    public function script(string $connectionId, string $baseUrl, string $username, string $password, string $database, string $script, ?string $parameter = null, ?Closure $onTransmit = null): string 
    {
        // Conservative supported subset of Claris OData script names.
        if (strlen($script) > 255 || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $script) !== 1) {
            throw new InvalidArgumentException('ODATA_SCRIPT_NAME_INVALID');
        }

        if ($parameter !== null && (preg_match('//u', $parameter) !== 1 || str_contains($parameter, "\0"))) {
            throw new InvalidArgumentException('ODATA_PARAMETER_INVALID');
        }

        $body = $parameter === null ? '' : json_encode(['scriptParameterValue' => $parameter], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $reply = $this->send($connectionId, $baseUrl, $username, $password, 'POST', '/fmi/odata/v4/'.$this->segment($database).'/Script.'.$script, $body, onTransmit: $onTransmit);

        $this->requireSuccess($reply);

        $document = $this->document($reply);
        $result = $document->scriptResult ?? null;

        if (!$result instanceof stdClass || !is_int($result->code ?? null)) {
            throw new RuntimeException('ODATA_SCRIPT_RESPONSE_INVALID');
        }

        if ($result->code !== 0) {
            throw new RuntimeException('ODATA_SCRIPT_FAILED');
        }

        if (!is_string($result->resultParameter ?? null)) {
            throw new RuntimeException('ODATA_SCRIPT_RESULT_INVALID');
        }

        return $result->resultParameter;
    }

    /**
    * Return the original bounded response for delivery evidence processing.
    * An HTTP response alone is not classified as confirmed delivery here.
    *
    * @param array<array-key, mixed> $fields
    * @return Response
    */
    public function create(string $connectionId, string $baseUrl, string $username, string $password, string $database, string $table, array $fields, ?Closure $onTransmit = null): array 
    {
        $this->segment($table);

        if ($fields === [] || in_array($table, ['Script', 'FileMaker_Tables'], true) || str_starts_with($table, 'Script.')) {
            throw new InvalidArgumentException('ODATA_RECORD_INVALID');
        }

        foreach ($fields as $name => $value) {
            if (!is_string($name) || trim($name) === '' || strlen($name) > 255 || preg_match('//u', $name) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0 || str_starts_with($name, '@')
                || str_contains($name, '@') || in_array($name, ['ROWID', 'ROWMODID'], true) || (!is_scalar($value) && $value !== null) || (is_float($value) && !is_finite($value))
                || (is_string($value) && (preg_match('//u', $value) !== 1 || str_contains($value, "\0")))) {
                throw new InvalidArgumentException('ODATA_RECORD_INVALID');
            }
        }

        return $this->send($connectionId, $baseUrl, $username, $password, 'POST', '/fmi/odata/v4/'.$this->segment($database).'/'.$this->segment($table), 
            json_encode((object) $fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), onTransmit: $onTransmit);
    }

    /**
     * @return Response
     */
    private function send(string $connectionId, string $baseUrl, string $username, string $password, string $method, string $path, string $body = '', ?Closure $onTransmit = null): array 
    {
        if ($username === '' || str_contains($username, ':') || preg_match('/[\x00-\x1f\x7f]/', $username) !== 0 || preg_match('/[\x00-\x1f\x7f]/', $password) !== 0) {
            throw new InvalidArgumentException('ODATA_CREDENTIALS_INVALID');
        }

        return $this->transport->request($connectionId, $baseUrl, $method, $path, 'Basic '.base64_encode($username.':'.$password), $body);
    }

    /** @param Response $reply */
    private function requireSuccess(array $reply): void
    {
        if (in_array($reply['status'], [401, 403], true)) {
            throw new RuntimeException('CONNECTION_AUTHENTICATION_FAILED');
        }

        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw new RuntimeException('ODATA_REQUEST_FAILED');
        }
    }

    /** @param Response $reply */
    private function document(array $reply): stdClass
    {
        $document = (new StrictJsonDecoder())->decode($reply['body'], StrictJsonDecoder::MAX_BYTES, StrictJsonDecoder::MAX_BYTES);

        if (!$document instanceof stdClass) {
            throw new RuntimeException('ODATA_RESPONSE_INVALID');
        }

        return $document;
    }

    /**
     * @param Response $reply
     * @return list<string>
     */
    private function names(array $reply): array
    {
        $this->requireSuccess($reply);
        $document = $this->document($reply);
        $items = $document->value ?? null;

        if (property_exists($document, '@odata.nextLink') || !is_array($items) || !array_is_list($items)) {
            throw new RuntimeException('ODATA_DISCOVERY_RESPONSE_INVALID');
        }

        $names = [];

        foreach ($items as $item) {
            if (!$item instanceof stdClass || !is_string($item->name ?? null)) {
                throw new RuntimeException('ODATA_DISCOVERY_RESPONSE_INVALID');
            }

            $this->segment($item->name);

            if (in_array($item->name, $names, true)) {
                throw new RuntimeException('ODATA_DISCOVERY_RESPONSE_INVALID');
            }

            $names[] = $item->name;
        }

        return $names;
    }

    private function segment(string $value): string
    {
        if (trim($value) === '' || strlen($value) > 255 || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) !== 0 || str_contains($value, '/') || str_contains($value, '\\')
            || in_array($value, ['.', '..'], true)) {
            throw new InvalidArgumentException('ODATA_CONFIGURATION_INVALID');
        }

        return rawurlencode($value);
    }
}