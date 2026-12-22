<?php

declare(strict_types=1);

it('stops first-party runtime files when WordPress is not bootstrapped', function(): void {
    expect(function_exists('proc_open'))->toBeTrue();

    $root = dirname(__DIR__, 2);
    $files = ["$root/filemaker-forms.php", "$root/uninstall.php",];

    foreach (['src', 'blocks'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$directory", FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->isLink() || $file->getExtension() !== 'php') {
                continue;
            }

            if ($directory === 'src' || $file->getFilename() === 'render.php') {
                $files[] = $file->getPathname();
            }
        }
    }

    expect(count($files))->toBeGreaterThan(4);

    foreach ($files as $file) {
        $code = 'require '.var_export($file, true).'; echo "DIRECT_ACCESS_CONTINUED";';

        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        expect(is_resource($process))->toBeTrue();

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_close($process);

        test()->assertSame(0, $status, "Unexpected exit status: {$file}");
        test()->assertSame('', $stdout, "Direct access continued or produced output: {$file}");
        test()->assertSame('', $stderr, "Direct access produced errors: {$file}");
    }
});