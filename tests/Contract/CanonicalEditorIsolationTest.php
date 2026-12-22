<?php

declare(strict_types=1);

it('does not pass canonical references into legacy public renderers', function(string $directory, mixed $reference): void {
    $root = dirname(__DIR__, 2);
    $file = $root.'/blocks/'.$directory.'/render.php';
    $attributes = ['formId' => 42, 'canonicalFormId' => $reference];
    $context = ['filemaker/formId' => 42, 'filemaker/canonicalFormId' => $reference];
    $code = 'define("ABSPATH", '.var_export($root.'/', true).');'.'$attributes = '.var_export($attributes, true).';'.'$block = (object) ["context" => '.var_export($context, true).'];'.'require '.var_export($file, true).';';
    $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

    expect(is_resource($process))->toBeTrue();

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    fclose($pipes[1]);
    fclose($pipes[2]);

    $status = proc_close($process);

    expect($status)->toBe(0);
    expect($stdout)->toBe('');
    expect($stderr)->toBe('');
})->with(['form', 'input', 'submit'])->with(['uuid' => ['b0000000-0000-4000-8000-000000000001'], 'malformed' => ['invalid'], 'array' => [['invalid']], 'null' => [null]]);