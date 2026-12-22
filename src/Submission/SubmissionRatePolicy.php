<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use InvalidArgumentException;

defined('ABSPATH') || exit;

final class SubmissionRatePolicy
{
    private readonly string $key;

    public function __construct(
        string $secret,
        private readonly int $peerLimit = 10,
        private readonly int $formLimit = 100,
        private readonly int $siteLimit = 500,
        private readonly int $window = 300,
        private readonly int $entryPeerLimit = 60,
        private readonly int $entrySiteLimit = 600
    ) {
        if (strlen($secret) < 32 || $window < 1 || $window > 3600 || min($peerLimit, $formLimit, $siteLimit, $entryPeerLimit, $entrySiteLimit) < 1 || max($peerLimit, $formLimit, $siteLimit, $entryPeerLimit, $entrySiteLimit) > 1000000) {
            throw new InvalidArgumentException('Invalid trusted admission policy.');
        }

        $this->key = hash_hmac('sha256', 'filemaker-forms:rate-buckets:v1', $secret, true);
    }

    /** @return list<array{key: string, start: int, expires: int, limit: int}> */
    public function buckets(SubmissionContext $context, string $peer, int $now): array 
    {
        $site = (string) $context->siteId;
        $form = "$site|$context->formId";

        return $this->make([
            ["peer|$form".'|'.$this->peer($peer), $this->peerLimit],
            ["form|$form", $this->formLimit],
            ["site|$site", $this->siteLimit]
        ], $now);
    }

    /** @return list<array{key: string, start: int, expires: int, limit: int}> */
    public function entryBuckets(int $siteId, string $peer, int $now): array
    {
        if ($siteId < 1) {
            throw new InvalidArgumentException('Invalid trusted site identity.');
        }

        return $this->make([["entry-peer|$siteId|".$this->peer($peer), $this->entryPeerLimit], ["entry-site|$siteId", $this->entrySiteLimit]], $now);
    }

    /**
     * @param list<array{string, int}> $identities
     * @return list<array{key: string, start: int, expires: int, limit: int}>
     */
    private function make(array $identities, int $now): array
    {
        if ($now < 1 || $now > 9007199252148991) {
            throw new InvalidArgumentException('Invalid trusted admission clock.');
        }

        $start = intdiv($now, $this->window) * $this->window;
        $result = [];

        foreach ($identities as [$identity, $limit]) {
            $result[] = [
                'key' => hash_hmac('sha256', $identity, $this->key),
                'start' => $start,
                'expires' => $start + $this->window,
                'limit' => $limit
            ];
        }

        usort($result, static fn(array $a, array $b): int => strcmp($a['key'], $b['key']));

        return $result;
    }

    private function peer(string $peer): string
    {
        $ip = @inet_pton($peer);

        if ($ip === false) {
            throw new InvalidArgumentException('Invalid direct peer address.');
        }

        if (strlen($ip) === 16 && substr($ip, 0, 12) === str_repeat("\0", 10)."\xff\xff") {
            $ip = substr($ip, 12);
        }

        return bin2hex($ip);
    }
}