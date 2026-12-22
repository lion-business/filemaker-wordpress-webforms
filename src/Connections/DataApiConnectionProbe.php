<?php

declare(strict_types=1);

namespace FileMakerForms\Connections;

use FileMakerForms\Support\SafeDiagnostics;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Result array{
 *   id: string,
 *   revision: int,
 *   authenticated: bool,
 *   logout_confirmed: bool
 * }
 */
final class DataApiConnectionProbe
{
    public function __construct(private ConnectionStore $store, private DataApiTransport $transport) 
    {}

    /** @return Result */
    public function test(int $siteId, string $connectionId, int $revision, string $database): array 
    {
        $session = new DataApiSession($this->store, $this->transport, $siteId, $connectionId, $revision, $database);

        try {
            $session->authenticate();
        } finally {
            $closed = $session->close();

            if (!$closed) {
                (new SafeDiagnostics())->record('CONNECTION_TEST_LOGOUT_UNCONFIRMED');
            }
        }

        return ['id' => $connectionId, 'revision' => $revision, 'authenticated' => true, 'logout_confirmed' => $closed];
    }
}