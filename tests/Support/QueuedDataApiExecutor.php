<?php

declare(strict_types=1);

final class QueuedDataApiExecutor
{
    /** @var list<array<int, mixed>> */
    public array $requests = [];

    /**
     * @param list<array{
     *   status: int,
     *   headers: array<string, string>,
     *   body: string
     * }> $replies
     */
    public function __construct(public array $replies) 
    {}

    /**
     * @param array<int, mixed> $options
     * @return array{ok: bool, status: int, ip: string}
     */
    public function __invoke(array $options): array
    {
        $this->requests[] = $options;
        $reply = array_shift($this->replies);

        if ($reply === null) {
            throw new RuntimeException('UNEXPECTED_DATA_API_REQUEST');
        }

        $executor = new RecordingDataApiExecutor();
        $executor->status = $reply['status'];
        $executor->headers = $reply['headers'];
        $executor->chunks = [$reply['body']];

        return $executor($options);
    }
}