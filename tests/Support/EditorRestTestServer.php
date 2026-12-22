<?php

declare(strict_types=1);

final class EditorRestTestServer extends WP_REST_Server
{
    public function send_header($key, $value): void {}
}