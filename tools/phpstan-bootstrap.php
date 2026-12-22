<?php

if (PHP_SAPI !== 'cli') {
    exit;
}

foreach (['DB_USER', 'DB_PASSWORD', 'DB_NAME', 'DB_HOST'] as $name) {
    if (!defined($name)) {
        define($name, 'static-analysis');
    }
}

if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}

if (!defined('DAY_IN_SECONDS')) {
    define('DAY_IN_SECONDS', 86400);
}