<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Contracts\StrictJsonDecoder;
use RuntimeException;
use stdClass;

defined('ABSPATH') || exit;

final class DataApiDiscovery
{
    public function __construct(
        private readonly ConnectionStore $store,
        private readonly DataApiTransport $transport,
    ) {}

    /** @return list<string> */
    public function files(int $siteId, string $connectionId, int $revision): array
    {
        $connection = $this->store->runtime($siteId, $connectionId, $revision);

        $reply = $this->transport->request($connectionId, $connection['base_url'], 'GET', '/fmi/data/v2/databases', 'Basic '.base64_encode("{$connection['username']}:{$connection['password']}"));

        if ($reply['status'] === 401 || $reply['status'] === 403) {
            throw new RuntimeException('CONNECTION_AUTHENTICATION_FAILED');
        }

        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw new RuntimeException('CONNECTION_DISCOVERY_FAILED');
        }

        $document = (new StrictJsonDecoder())->decode($reply['body']);
        $messages = $document instanceof stdClass ? ($document->messages ?? null) : null;
        $message = is_array($messages) ? ($messages[0] ?? null) : null;
        $response = $document instanceof stdClass ? ($document->response ?? null) : null;

        if (!$message instanceof stdClass || ($message->code ?? null) !== '0' || !$response instanceof stdClass) {
            throw new RuntimeException('CONNECTION_DISCOVERY_FAILED');
        }

        $names = [];
        $this->collectNames($response->databases ?? null, $names, false);

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    public function layouts(int $siteId, string $connectionId, int $revision, string $database): array 
    {
        $session = new DataApiSession($this->store, $this->transport, $siteId, $connectionId, $revision, $database);

        $response = $session->run(static fn(DataApiSession $api): stdClass => $api->layoutNames());

        $names = [];
        $this->collectNames($response->layouts ?? null, $names, true);

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    public function scripts(int $siteId, string $connectionId, int $revision, string $database): array 
    {
        $session = new DataApiSession($this->store, $this->transport, $siteId, $connectionId, $revision, $database);
        $response = $session->run(static fn(DataApiSession $api): stdClass => $api->scriptNames());

        $names = [];
        $this->collectNames($response->scripts ?? null, $names, true, 'folderScriptNames');
        $counts = array_count_values($names);

        return array_values(array_filter($names, static fn(string $name): bool => $name !== '-' && $counts[$name] === 1));
    }

    public function layoutMetadata(int $siteId, string $connectionId, int $revision, string $database, string $layout): stdClass 
    {
        $session = new DataApiSession($this->store, $this->transport, $siteId, $connectionId, $revision, $database);

        return $session->run(static fn(DataApiSession $api): stdClass => $api->layoutMetadata($layout));
    }

    /** @param list<string> $names */
    private function collectNames(mixed $items, array &$names, bool $allowFolders, string $folderKey = 'folderLayoutNames'): void
    {
        if (!is_array($items) || !array_is_list($items)) {
            throw new RuntimeException('CONNECTION_DISCOVERY_RESPONSE_INVALID');
        }

        foreach ($items as $item) {
            if (!$item instanceof stdClass) {
                throw new RuntimeException('CONNECTION_DISCOVERY_RESPONSE_INVALID');
            }

            if ($allowFolders && ($item->isFolder ?? false) === true) {
                $this->collectNames($item->{$folderKey} ?? null, $names, true, $folderKey);
                
                continue;
            }

            $name = $item->name ?? null;

            if (!is_string($name)) {
                throw new RuntimeException('CONNECTION_DISCOVERY_RESPONSE_INVALID');
            }

            if (trim($name) === '' || strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f]/', $name) !== 0 || str_contains($name, '/') || str_contains($name, '\\') || in_array($name, ['.', '..'], true)) {
                continue;
            }

            $names[] = $name;
        }
    }
}