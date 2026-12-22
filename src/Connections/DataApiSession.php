<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\StrictJsonDecoder;
use FileMakerForms\Support\SafeDiagnostics;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

defined('ABSPATH') || exit;

/** @phpstan-import-type Response from DataApiTransport */
final class DataApiSession
{
    private const IDLE_SECONDS = 840;
    private ?string $token = null;
    private ?string $origin = null;
    private int $lastUsed = 0;
    private readonly string $databasePath;
    /** @var Closure(): int */
    private readonly Closure $clock;

    /** @param (Closure(): int)|null $clock */
    public function __construct(private ConnectionStore $store, private DataApiTransport $transport, private int $siteId, private string $connectionId, private int $revision, private string $database, ?Closure $clock = null) 
    {
        if ($siteId < 1 || !CanonicalFormRecord::isUuid($connectionId) || $revision < 1 || $revision > 9007199254740991 || trim($database) === '' || strlen($database) > 255 || preg_match('//u', $database) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $database) !== 0 || str_contains($database, '/') || str_contains($database, '\\') || in_array($database, ['.', '..'], true)) {
            throw new InvalidArgumentException('CONNECTION_SESSION_SCOPE_INVALID');
        }

        $this->databasePath = '/fmi/data/v2/databases/'.rawurlencode($database);
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * @template T
     * @param Closure(self): T $operation
     * @return T
     */
    public function run(Closure $operation): mixed
    {
        try {
            return $operation($this);
        } finally {
            if (!$this->close()) {
                (new SafeDiagnostics())->record('CONNECTION_SESSION_LOGOUT_UNCONFIRMED');
            }
        }
    }

    public function authenticate(): void
    {
        $this->ensureOpen();
    }

    public function layoutNames(): stdClass
    {
        return $this->metadata('/layouts');
    }

    public function scriptNames(): stdClass
    {
        return $this->metadata('/scripts');
    }

    public function layoutMetadata(string $layout): stdClass
    {
        if (trim($layout) === '' || strlen($layout) > 255 || preg_match('//u', $layout) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $layout) !== 0 || str_contains($layout, '/')
            || str_contains($layout, '\\') || in_array($layout, ['.', '..'], true)) {
            throw new InvalidArgumentException('CONNECTION_LAYOUT_INVALID');
        }

        return $this->metadata('/layouts/'.rawurlencode($layout));
    }

    /**
     * @return Response
     * @param array<array-key, mixed> $query
     */
    public function requestOnce(string $method, string $relativePath, string $body = '', array $query = []): array 
    {
        if (!in_array($method, ['GET', 'POST', 'PATCH', 'DELETE'], true) || strlen($relativePath) > 4096 || preg_match('#^/layouts/(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2}|/)+$#D', $relativePath) !== 1
            || strlen($body) > DataApiTransport::MAX_REQUEST_BYTES || (in_array($method, ['GET', 'DELETE'], true) && $body !== '')) {
            throw new InvalidArgumentException('CONNECTION_OPERATION_INVALID');
        }

        foreach (explode('/', $relativePath) as $segment) {
            $decoded = rawurldecode($segment);

            if (in_array($decoded, ['.', '..'], true) || str_contains($decoded, '/') || str_contains($decoded, '\\') || preg_match('/[\x00-\x1f\x7f]/', $decoded) !== 0) {
                throw new InvalidArgumentException('CONNECTION_OPERATION_INVALID');
            }
        }

        $reply = $this->send($method, $relativePath, $body, $query);

        if ($this->expired($reply)) {
            $this->forget();
            throw new RuntimeException('CONNECTION_SESSION_EXPIRED');
        }

        return $reply;
    }

    public function close(): bool
    {
        $token = $this->token;
        $origin = $this->origin;

        $this->forget();

        if ($token === null) {
            return true;
        }

        if ($origin === null) {
            return false;
        }

        try {
            $reply = $this->transport->request($this->connectionId, $origin, 'DELETE', $this->databasePath.'/sessions/'.rawurlencode($token), "Bearer $token");

            $this->success($reply, true);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, int|string|bool> */
    public function __debugInfo(): array
    {
        return ['connection_id' => $this->connectionId, 'revision' => $this->revision, 'database' => $this->database, 'authenticated' => $this->token !== null];
    }

    /** @return array<never, never> */
    public function __serialize(): array
    {
        throw new RuntimeException('CONNECTION_SESSION_SERIALIZATION_FORBIDDEN');
    }

    private function metadata(string $relativePath): stdClass
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $reply = $this->send('GET', $relativePath);

            if (!$this->expired($reply)) {
                return $this->success($reply);
            }

            $this->forget();
        }

        throw new RuntimeException('CONNECTION_SESSION_EXPIRED');
    }

    /**
    * @param array<array-key, mixed> $query
    * @return Response
    */
    private function send(string $method, string $relativePath, string $body = '', array $query = []): array 
    {
        $this->ensureOpen();
        $token = $this->token;
        $origin = $this->origin;

        if ($token === null || $origin === null) {
            throw new RuntimeException('CONNECTION_SESSION_UNAVAILABLE');
        }

        $reply = $this->transport->request($this->connectionId, $origin, $method, $this->databasePath.$relativePath, 'Bearer '.$token, $body, $query);

        $this->lastUsed = $this->now();

        return $reply;
    }

    private function ensureOpen(): void
    {
        $context = $this->store->runtime($this->siteId, $this->connectionId, $this->revision);
        $now = $this->now();

        if ($this->token !== null && $now >= $this->lastUsed && $now - $this->lastUsed < self::IDLE_SECONDS) {
            return;
        }

        if ($this->token !== null && !$this->close()) {
            (new SafeDiagnostics())->record('CONNECTION_SESSION_LOGOUT_UNCONFIRMED');
        }

        $this->origin = $context['base_url'];

        $reply = $this->transport->request($this->connectionId, $context['base_url'], 'POST', $this->databasePath.'/sessions', 'Basic '.base64_encode($context['username'].':'.$context['password']), '{}');
        $headerToken = $reply['headers']['x-fm-data-access-token'] ?? null;

        if ($headerToken !== null) {
            if (!$this->validToken($headerToken)) {
                throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
            }

            $this->token = $headerToken;
        }

        $response = $this->success($reply, true);
        $bodyToken = $response->token ?? null;

        if (!is_string($bodyToken) || !$this->validToken($bodyToken) || ($headerToken !== null && !hash_equals($headerToken, $bodyToken))) {
            throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
        }

        $this->token = $bodyToken;
        $this->lastUsed = $this->now();
    }

    /** @param Response $reply */
    private function expired(array $reply): bool
    {
        if ($reply['status'] === 401) {
            return true;
        }

        try {
            $document = $this->document($reply);

            return $document->messages[0]->code === '952';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param Response $reply
     */
    private function success(array $reply, bool $authentication = false): stdClass
    {
        if ($reply['status'] === 401 || $reply['status'] === 403) {
            throw new RuntimeException('CONNECTION_AUTHENTICATION_FAILED');
        }

        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
        }

        $document = $this->document($reply, $authentication);

        if ($document->messages[0]->code !== '0') {
            throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
        }

        return $document->response;
    }

    /**
     * @param Response $reply
     */
    private function document(array $reply, bool $authentication = false): stdClass
    {
        try {
            if ($authentication) {
                $document = (new StrictJsonDecoder())->decode($reply['body'], 16384);
            } else {
                if (strlen($reply['body']) > DataApiTransport::MAX_RESPONSE_BYTES) {
                    throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
                }

                $document = json_decode($reply['body'], false, 64, JSON_THROW_ON_ERROR);
            }
        } catch (Throwable) {
            throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
        }

        if (!$document instanceof stdClass) {
            throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
        }

        $messages = $document->messages ?? null;
        $message = is_array($messages) ? ($messages[0] ?? null) : null;

        if (!($document->response ?? null) instanceof stdClass || !is_array($messages) || count($messages) !== 1 || !$message instanceof stdClass || !is_string($message->code ?? null)) {
            throw new RuntimeException('CONNECTION_PROTOCOL_INVALID');
        }

        return $document;
    }

    private function validToken(string $token): bool
    {
        return strlen($token) <= 4096 && preg_match('/^[A-Za-z0-9._~-]+$/D', $token) === 1;
    }

    private function forget(): void
    {
        $this->token = null;
        $this->origin = null;
        $this->lastUsed = 0;
    }

    private function now(): int
    {
        $now = ($this->clock)();

        if ($now < 1) {
            throw new RuntimeException('CONNECTION_CLOCK_INVALID');
        }

        return $now;
    }
}