<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

if (!function_exists('proc_open')) {
    fwrite(STDERR, "proc_open is required for PHP lint checks.\n");
    exit(1);
}

$root = dirname(__DIR__);
$files = [$root.'/filemaker-forms.php'];

foreach (['src', 'blocks', 'tests', 'tools'] as $directory) {
    $path = $root.'/'.$directory;

    if (!is_dir($path)) {
        continue;
    }

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file->isFile() && !$file->isLink() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
}

sort($files);
$failed = false;

foreach ($files as $file) {
    $process = proc_open([PHP_BINARY, '-l', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    if (!is_resource($process)) {
        fwrite(STDERR, "Unable to start PHP lint.\n");
        exit(1);
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    if (proc_close($process) !== 0) {
        $failed = true;
        fwrite(STDERR, $stdout.$stderr);
    }
}

echo count($files)." first-party PHP files checked.\n";

exit($failed ? 1 : 0);