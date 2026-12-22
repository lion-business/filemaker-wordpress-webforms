<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use WP_Post;

defined('ABSPATH') || exit;

final class WordPressSubmissionAccess
{
    public const COOKIE_NAME = '__Host-fm_forms_browser';

    public function __construct(private readonly SubmissionContextToken $tokens, private SubmissionBrowserScope $browsers) 
    {}

    public static function fromWordPress(): self
    {
        $secret = wp_salt('auth');

        return new self(new SubmissionContextToken($secret), new SubmissionBrowserScope($secret));
    }

    public function newBrowserCookie(int $now): string
    {
        return $this->browsers->issue($now);
    }

    /**
     * @return array{
     *     expires: int,
     *     path: string,
     *     secure: bool,
     *     httponly: bool,
     *     samesite: string
     * }
     */
    public function cookieOptions(int $now): array
    {
        if ($now < 1 || $now > 9007199254654591) {
            throw new \InvalidArgumentException('Invalid trusted cookie clock.');
        }

        return ['expires' => $now + SubmissionBrowserScope::LIFETIME, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax'];
    }

    public function browserScope(string $cookie, int $now): string
    {
        $userId = get_current_user_id();

        return $this->browsers->resolve($cookie, get_current_blog_id(), $userId, $userId > 0 ? wp_get_session_token() : '', $now);
    }

    public function pageAllowed(int $pageId): bool
    {
        if ($pageId < 1) {
            return false;
        }

        $post = get_post($pageId);

        if (!$post instanceof WP_Post || (int) $post->ID !== $pageId || !is_post_type_viewable($post->post_type) || !in_array($post->post_status, ['publish', 'private'], true)) {
            return false;
        }

        if (!is_post_publicly_viewable($post) && !current_user_can('read_post', $pageId)) {
            return false;
        }

        return !post_password_required($post);
    }

    public function nonceValid(string $nonce, string $action): bool
    {
        return wp_verify_nonce($nonce, $action) !== false;
    }

    /** @return array{context: string, nonce: string, expires: int} */
    public function renderContext(CanonicalFormRecord $form, SubmissionContext $placement, string $cookie, int $now): array 
    {
        $this->assertSite($placement);

        (new SubmissionAuthorization($this->tokens))->assertCurrent($form, $placement);

        if (!$this->pageAllowed($placement->pageId)) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        $scope = $this->browserScope($cookie, $now);

        return [
            'context' => $this->tokens->issue($placement, $scope, $now),
            'nonce' => wp_create_nonce($this->tokens->nonceAction($placement, $scope)),
            'expires' => $now + SubmissionContextToken::LIFETIME
        ];
    }

    public function authorize(string $method, ParsedSubmission $request, CanonicalFormRecord $form, SubmissionContext $placement, string $cookie,int $now): void 
    {
        $this->assertSite($placement);

        (new SubmissionAuthorization($this->tokens))->authorize($method, $request, $form, $placement, $this->browserScope($cookie, $now), $now, $this->pageAllowed(...), $this->nonceValid(...));
    }

    private function assertSite(SubmissionContext $placement): void
    {
        if (get_current_blog_id() !== $placement->siteId) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }
    }
}