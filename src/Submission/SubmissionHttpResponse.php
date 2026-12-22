<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

defined('ABSPATH') || exit;

final class SubmissionHttpResponse
{
    /** @var array<string, string> */
    public readonly array $headers;

    /**
     * @param array<string, mixed> $body
     * @param null|array{
     *     expires: int, path: string, secure: bool,
     *     httponly: bool, samesite: string
     * } $cookieOptions
     */
    public function __construct(public readonly int $status, public readonly array $body, private readonly ?string $browserCookie = null, private readonly ?array $cookieOptions = null) 
    {
        $headers = [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => 'private, no-store, max-age=0, must-revalidate',
            'Pragma' => 'no-cache',
            'Vary' => 'Cookie',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ];

        if ($status === 405) {
            $headers['Allow'] = 'POST';
        }

        if ($status === 429) {
            $headers['Retry-After'] = '300';
        }

        $this->headers = $headers;
    }

    public function browserCookie(): ?string
    {
        return $this->browserCookie;
    }

    /**
     * @return null|array{
     *     expires: int, path: string, secure: bool,
     *     httponly: bool, samesite: string
     * }
     */
    public function cookieOptions(): ?array
    {
        return $this->cookieOptions;
    }
}