<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\CanonicalLiveForm;
use FileMakerForms\Presentation\PlacementReturn;
use InvalidArgumentException;
use Throwable;

defined('ABSPATH') || exit;

final class LocalSubmissionEndpoints
{
    private const ACTIONS = ['prepare' => 'filemaker_form_prepare_v2', 'submit' => 'filemaker_form_submit_v2', 'result' => 'filemaker_form_result_v2'];
    /** @var Closure(): LocalSubmissionRuntime */
    private readonly Closure $factory;

    /** @param (Closure(): LocalSubmissionRuntime)|null $factory */
    public function __construct(?Closure $factory = null)
    {
        $this->factory = $factory ?? static fn (): LocalSubmissionRuntime => LocalSubmissionRuntime::fromWordPress();
    }

    public static function url(string $operation, int $pageId, string $placementId = ''): string 
    {
        if (!isset(self::ACTIONS[$operation]) || $pageId < 1 || ($operation !== 'result' && !CanonicalFormRecord::isUuid($placementId))) {
            throw new InvalidArgumentException('PUBLIC_FORM_URL_INVALID');
        }

        $args = ['action' => self::ACTIONS[$operation], 'fm_page' => $pageId];

        if ($operation !== 'result') {
            $args['fm_placement'] = $placementId;
        }

        return add_query_arg($args, admin_url('admin-post.php'));
    }

    public function register(): void
    {
        foreach (self::ACTIONS as $operation => $action) {
            add_action('admin_post_'.$action, [$this, $operation]);
            add_action('admin_post_nopriv_'.$action, [$this, $operation]);
        }
    }

    public function prepare(): never
    {
        $this->handle('prepare');
    }

    public function submit(): never
    {
        $this->handle('submit');
    }

    public function result(): never
    {
        $this->handle('result');
    }

    /**
     * @param array<array-key, mixed> $server
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $cookies
     * @param array<array-key, mixed> $files
     */
    public function dispatch(string $operation, array $server, array $query, array $cookies, mixed $stream, int $now, array $files = []): SubmissionHttpResponse 
    {
        try {
            $method = $this->text($server, 'REQUEST_METHOD', 16);

            if ($method !== 'POST') {
                return new SubmissionHttpResponse(405, ['code' => 'METHOD_NOT_ALLOWED']);
            }

            if (!is_ssl()) {
                return new SubmissionHttpResponse(403, ['code' => 'HTTPS_REQUIRED']);
            }

            if ($files !== [] || $this->text($server, 'HTTP_CONTENT_ENCODING', 255) !== '') {
                return new SubmissionHttpResponse(415, ['code' => 'UNSUPPORTED_REQUEST']);
            }

            if (!isset(self::ACTIONS[$operation])) {
                throw new InvalidArgumentException('PUBLIC_FORM_OPERATION_INVALID');
            }

            $length = $this->text($server, 'CONTENT_LENGTH', 24);

            if ($length !== '' && (preg_match('/^[0-9]{1,18}$/D', $length) !== 1 || (int) $length > PublicSubmissionParser::MAX_BYTES)) {
                return new SubmissionHttpResponse(413, ['code' => 'REQUEST_TOO_LARGE']);
            }

            $page = $this->text($query, 'fm_page', 16);

            if (preg_match('/^[1-9][0-9]{0,15}$/D', $page) !== 1 || (int) $page > 9007199254740991) {
                throw new InvalidArgumentException('PUBLIC_FORM_PAGE_INVALID');
            }

            $pageId = (int) $page;
            $placement = $this->text($query, 'fm_placement', 36);

            if ($operation !== 'result' && !CanonicalFormRecord::isUuid($placement)) {
                throw new InvalidArgumentException('PUBLIC_FORM_PLACEMENT_INVALID');
            }

            $origin = $this->text($server, 'HTTP_ORIGIN', 2048);
            $cookie = $this->text($cookies, WordPressSubmissionAccess::COOKIE_NAME, 256);
            // Use the direct peer only; do not trust forwarded IP headers.
            $peer = $this->text($server, 'REMOTE_ADDR', 45);

            if (filter_var($peer, FILTER_VALIDATE_IP) === false) {
                throw new InvalidArgumentException('PUBLIC_FORM_PEER_INVALID');
            }

            $media = $this->text($server, 'CONTENT_TYPE', 255);
            $runtime = ($this->factory)();

            if ($operation === 'prepare') {
                if ((new PublicSubmissionParser())->read($stream) !== '') {
                    throw new InvalidArgumentException('PUBLIC_FORM_BOOTSTRAP_BODY_INVALID');
                }

                $response = $runtime->handler->bootstrap($method, $origin, $pageId, $placement, $cookie, $peer, $now);

                if ($response->status !== 200) {
                    return $response;
                }

                $saved = $runtime->bridge->resolvedPlacement();

                if ($saved === null) {
                    throw new InvalidArgumentException('PUBLIC_FORM_PLACEMENT_MISSING');
                }

                $html = (new CanonicalLiveForm())->render($saved, get_locale(), $response->body);

                return new SubmissionHttpResponse(200, ['html' => $html], $response->browserCookie(), $response->cookieOptions());
            }

            if ($operation === 'submit') {
                $response = $runtime->handler->submit($method, $origin, $media, $stream, $pageId, $placement, $cookie, $peer, $now);

                if ($response->status !== 200) {
                    return $response;
                }

                $token = $response->body['receipt'] ?? null;

                if (!is_string($token)) {
                    throw new InvalidArgumentException('PUBLIC_FORM_RECEIPT_MISSING');
                }
            } else {
                if (preg_match('/^application\/x-www-form-urlencoded(?:\s*;\s*charset=utf-8)?$/iD', $media) !== 1) {
                    return new SubmissionHttpResponse(415, ['code' => 'UNSUPPORTED_REQUEST']);
                }

                $body = (new PublicSubmissionParser())->read($stream);

                if (strlen($body) > 8192 || preg_match('/^receipt=([^&]*)$/D', $body, $match) !== 1 || preg_match('/%(?![a-f0-9]{2})/i', $match[1]) !== 0) {
                    throw new InvalidArgumentException('PUBLIC_FORM_RECEIPT_INVALID');
                }

                $token = rawurldecode(str_replace('+', ' ', $match[1]));
            }

            // Success comes from a verified receipt read, not the POST alone.
            $response = $runtime->handler->receipt($method, $origin, $token, $cookie, $peer, $now);

            if (!in_array($response->status, [200, 503], true)) {
                return $response;
            }

            return new SubmissionHttpResponse($response->status, [...$response->body, 'receipt' => $token]);
        } catch (ContractViolation $e) {
            return new SubmissionHttpResponse($e->reason === 'REQUEST_TOO_LARGE' ? 413 : 400, ['code' => $e->reason === 'REQUEST_TOO_LARGE' ? 'REQUEST_TOO_LARGE' : 'INVALID_SUBMISSION']);

        } catch (InvalidArgumentException) {
            return new SubmissionHttpResponse(400, ['code' => 'INVALID_SUBMISSION']);
        } catch (Throwable) {
            return new SubmissionHttpResponse(503, ['code' => 'SERVICE_UNAVAILABLE']);
        }
    }

    private function handle(string $operation): never
    {
        $stream = fopen('php://input', 'rb');

        try {
            $response = $this->dispatch($operation, $_SERVER, $_GET, $_COOKIE, $stream, time(), $_FILES);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $json = is_string($accept) && str_contains(strtolower($accept), 'application/json');
        $page = $_GET['fm_page'] ?? '';
        $pageId = is_string($page) && ctype_digit($page) ? (int) $page : 0;

        $this->emit($response, $json, $pageId);
    }

    private function emit(SubmissionHttpResponse $response, bool $json, int $pageId): never {
        if (headers_sent()) {
            exit;
        }

        $cookie = $response->browserCookie();
        $options = $response->cookieOptions();

        if ($cookie !== null && ($options === null || !setcookie(WordPressSubmissionAccess::COOKIE_NAME, $cookie, $options))) {
            $response = new SubmissionHttpResponse(503, ['code' => 'SERVICE_UNAVAILABLE']);
        }
        
        if (!$json && !is_string($response->body['html'] ?? null)) {
            $placementId = $_GET['fm_placement'] ?? '';
            $browser = $response->browserCookie() ?? ($_COOKIE[WordPressSubmissionAccess::COOKIE_NAME] ?? '');

            if (is_string($placementId) && is_string($browser) && strlen($browser) <= 256) {
                $returnUrl = PlacementReturn::url($response, $pageId, $placementId, $browser);

                if ($returnUrl !== null && wp_safe_redirect($returnUrl, 303)) {
                    exit;
                }
            }
        }
        
        status_header($response->status);

        foreach ($response->headers as $name => $value) {
            if ($name !== 'Content-Type' && $name !== 'Vary') {
                header($name.': '.$value);
            }
        }

        header('Vary: Cookie, Accept');
        header('Referrer-Policy: '.($json ? 'no-referrer' : 'same-origin'));
        header('Content-Type: '.($json ? 'application/json' : 'text/html').'; charset=UTF-8');

        if ($json) {
            echo wp_json_encode($response->body);
            exit;
        }
        ?>
        <!doctype html>
        <html <?php language_attributes(); ?>>
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title><?= esc_html__('Form', 'filemaker-forms'); ?></title>
            <?php wp_print_styles(); ?>
            <style>
                body {
                    font-family: system-ui, sans-serif;
                    margin: 2rem auto;
                    padding: 0 1rem;
                    max-width: 60rem;
                }
                input, select, textarea, button { font: inherit; }
                button { cursor: pointer; }
                .screen-reader-text {
                    position: absolute;
                    width: 1px;
                    height: 1px;
                    padding: 0;
                    overflow: hidden;
                    clip-path: inset(50%);
                    white-space: nowrap;
                }
            </style>
        </head>
        <body>
        <main>
            <h1><?= esc_html__('Form', 'filemaker-forms'); ?></h1>
            <?php if ($response->status === 200 && is_string($response->body['html'] ?? null)): ?>
                <?= $response->body['html']; ?>
            <?php else: ?>
                <?php $state = $response->status === 200 ? ($response->body['status'] ?? '') : '';
                $message = match ($state) {
                    'accepted' => __('Your answers have been received.', 'filemaker-forms'),
                    'pending' => __('Your submission is still being processed. Check its status before submitting again.', 'filemaker-forms'),
                    'rejected' => __('Your submission was not accepted.', 'filemaker-forms'),
                    'error' => __('Your submission could not be completed.', 'filemaker-forms'),
                    default => __('The result could not be confirmed. Check its status before submitting again.', 'filemaker-forms')
                };
                ?>
                <p role="status"><?= esc_html($message); ?></p>
                <?php if (is_string($response->body['receipt'] ?? null) && $pageId > 0): ?>
                    <form method="post" action="<?= esc_url(self::url('result', $pageId)); ?>">
                        <input type="hidden" name="receipt" value="<?= esc_attr($response->body['receipt']); ?>">
                        <button type="submit"><?= esc_html__('Check submission status', 'filemaker-forms'); ?></button>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($pageId > 0 && WordPressSubmissionAccess::fromWordPress()->pageAllowed($pageId)): $back = get_permalink($pageId); ?>
                <?php if (is_string($back)): ?>
                    <p>
                        <a href="<?= esc_url($back); ?>"><?= esc_html__('Return to the page', 'filemaker-forms'); ?></a>
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </main>
        </body>
        </html>
        <?php
        exit;
    }

    /** @param array<array-key, mixed> $input */
    private function text(array $input, string $key, int $max): string 
    {
        $value = $input[$key] ?? '';

        if (!is_string($value) || strlen($value) > $max || str_contains($value, "\0")) {
            throw new InvalidArgumentException('PUBLIC_FORM_INPUT_INVALID');
        }

        return $value;
    }
}