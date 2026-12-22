<?php

declare(strict_types=1);

final class RecordingDataApiExecutor
{
    public int $calls = 0;
    public int $status = 200;
    public string $ip = '93.184.216.34';
    public bool $complete = true;
    /** @var array<int, mixed> */
    public array $options = [];
    /** @var array<string, string> */
    public array $headers = ['Content-Type' => 'application/json'];
    /** @var list<string> */
    public array $extraHeaderLines = [];
    /** @var list<string> */
    public array $chunks = ['{"response":{},"messages":[{"code":"0"}]}'];

    /**
     * @param array<int, mixed> $options
     * @return array{ok: bool, status: int, ip: string}
     */
    public function __invoke(array $options): array
    {
        $this->calls++;
        $this->options = $options;

        $lines = ["HTTP/1.1 {$this->status} Test\r\n"];

        foreach ($this->headers as $name => $value) {
            $lines[] = $name.': '.$value."\r\n";
        }

        $lines = [...$lines, ...$this->extraHeaderLines, "\r\n"];

        foreach ($lines as $line) {
            if (($options[CURLOPT_HEADERFUNCTION])(null, $line) !== strlen($line)) {
                return ['ok' => false, 'status' => $this->status, 'ip' => $this->ip];
            }
        }

        foreach ($this->chunks as $chunk) {
            if (($options[CURLOPT_WRITEFUNCTION])(null, $chunk) !== strlen($chunk)) {
                return ['ok' => false, 'status' => $this->status, 'ip' => $this->ip];
            }
        }

        return ['ok' => $this->complete, 'status' => $this->status, 'ip' => $this->ip];
    }
}