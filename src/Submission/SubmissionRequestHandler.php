<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use Throwable;

defined('ABSPATH') || exit;

final class SubmissionRequestHandler
{
    public function __construct(private WordPressSubmissionAccess $access, private SubmissionDeliveryCoordinator $delivery, private SubmissionAdmissionStore $store, private SubmissionDeploymentResolver $deployments) 
    {}

    public function bootstrap(string $method, string $origin, int $pageId, string $placementId, string $cookie, string $peer, int $now): SubmissionHttpResponse 
    {
        return $this->boundary($method, $origin, $peer, $now, true, function() use($pageId, $placementId, $cookie, $now): SubmissionHttpResponse {
            $d = $this->deployment($pageId, $placementId);
            $newCookie = null;

            try {
                $this->access->browserScope($cookie, $now);
            } catch (ContractViolation $e) {
                if ($e->reason !== 'SUBMISSION_BROWSER_REQUIRED') {
                    throw $e;
                }

                $cookie = $this->access->newBrowserCookie($now);
                $newCookie = $cookie;
            }

            $render = $this->access->renderContext($d->form, $d->context, $cookie, $now);

            return new SubmissionHttpResponse(200, $render, $newCookie, $newCookie === null ? null : $this->access->cookieOptions($now));
        });
    }

    public function submit(string $method, string $origin, string $media, mixed $stream, int $pageId, string $placementId, string $cookie, string $peer, int $now, string $contentEncoding = ''): SubmissionHttpResponse {
        return $this->boundary($method, $origin, $peer, $now, false, function() use($media, $stream, $pageId, $placementId, $cookie, $peer, $now, $contentEncoding): SubmissionHttpResponse {
            if ($contentEncoding !== '') {
                throw new ContractViolation('REQUEST_MEDIA_UNSUPPORTED');
            }

            $parser = new PublicSubmissionParser();
            $request = $parser->parse($parser->read($stream), $media);
            $d = $this->deployment($pageId, $placementId);

            $this->access->authorize('POST', $request, $d->form, $d->context, $cookie, $now);

            $receipt = $this->delivery->submit($d->form, $d->context, $request, $d->deployedKeys, $this->access->browserScope($cookie, $now), $peer, $d->destinationId, $d->destinationRevision, $d->locale, $now);

            return new SubmissionHttpResponse(200, ['receipt' => $receipt]);
        });
    }

    public function receipt(string $method, string $origin, string $token, string $cookie, string $peer, int $now): SubmissionHttpResponse 
    {
        return $this->boundary($method, $origin, $peer, $now, false, fn(): SubmissionHttpResponse => new SubmissionHttpResponse(200, $this->delivery->receipt($token, get_current_blog_id(), $this->access->browserScope($cookie, $now), $now)));
    }

    private function deployment(int $pageId, string $placementId): SubmissionDeployment 
    {
        if ($pageId < 1 || !CanonicalFormRecord::isUuid($placementId)) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        $site = get_current_blog_id();
        $d = $this->deployments->resolve($site, $pageId, $placementId);

        if ($d === null || $d->context->siteId !== $site || $d->context->pageId !== $pageId || $d->context->placementId !== $placementId) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        return $d;
    }

    /** @param Closure(): SubmissionHttpResponse $operation */
    private function boundary( string $method, string $origin, string $peer, int $now, bool $originRequired, Closure $operation): SubmissionHttpResponse 
    {
        try {
            if ($method !== 'POST') {
                return new SubmissionHttpResponse(405, ['code' => 'METHOD_NOT_ALLOWED']);
            }

            if (!is_ssl()) {
                return new SubmissionHttpResponse(403, ['code' => 'HTTPS_REQUIRED']);
            }

            if (!$this->sameOrigin($origin, $originRequired)) {
                return new SubmissionHttpResponse(403, ['code' => 'ORIGIN_DENIED']);
            }

            $this->store->consumeEntry(get_current_blog_id(), $peer, $now);

            return $operation();
        } catch (ContractViolation $e) {
            [$status, $code] = match ($e->reason) {
                'SUBMISSION_RATE_LIMITED' => [429, 'RATE_LIMITED'],
                'REQUEST_TOO_LARGE', 'JSON_TOO_LARGE' => [413, 'REQUEST_TOO_LARGE'],
                'REQUEST_MEDIA_UNSUPPORTED' => [415, 'UNSUPPORTED_REQUEST'],
                'SUBMISSION_RECEIPT_INVALID', 'SUBMISSION_RECEIPT_UNAVAILABLE' => [403, 'RESULT_UNAVAILABLE'],
                'SUBMISSION_UNAVAILABLE', 'SUBMISSION_CONTEXT_INVALID',
                'SUBMISSION_NONCE_INVALID', 'SUBMISSION_BROWSER_REQUIRED' => [403, 'FORM_UNAVAILABLE'],
                default => [400, 'INVALID_SUBMISSION']
            };

            return new SubmissionHttpResponse($status, ['code' => $code]);
        } catch (Throwable) {
            return new SubmissionHttpResponse(503, ['code' => 'SERVICE_UNAVAILABLE']);
        }
    }

    private function sameOrigin(string $origin, bool $required): bool
    {
        if ($origin === '') {
            return !$required;
        }

        if (strlen($origin) > 2048 || preg_match('/[\x00-\x20\x7f]/', $origin) !== 0) {
            return false;
        }

        $actual = $this->origin($origin, true);

        return $actual !== null && $actual === $this->origin(home_url('/'), false);
    }

    private function origin(string $url, bool $header): ?string
    {
        $parts = @parse_url($url);

        if ($parts === false || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || ($header && isset($parts['path']))
            || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        return $scheme.'://'.strtolower($parts['host']).':'.$port;
    }
}