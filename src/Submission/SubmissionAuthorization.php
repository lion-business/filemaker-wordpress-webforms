<?php
declare(strict_types=1);

namespace FileMakerForms\Submission;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;

defined('ABSPATH') || exit;

final class SubmissionAuthorization
{
    public function __construct(private readonly SubmissionContextToken $tokens) 
    {}

    /**
     * @param Closure(int): bool $canAccessPage
     * @param Closure(string, string): bool $verifyNonce
     */
    public function authorize(string $method, ParsedSubmission $request, CanonicalFormRecord $currentForm, SubmissionContext $currentPlacement, string $visitorScope, int $now, Closure $canAccessPage, Closure $verifyNonce): void {
        if ($method !== 'POST') {
            throw new ContractViolation('SUBMISSION_METHOD_INVALID');
        }

        $this->assertCurrent($currentForm, $currentPlacement);
        $this->tokens->verify($request->context, $currentPlacement, $visitorScope, $now);

        if ($canAccessPage($currentPlacement->pageId) !== true) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        if ($verifyNonce($request->nonce, $this->tokens->nonceAction($currentPlacement, $visitorScope)) !== true) {
            throw new ContractViolation('SUBMISSION_NONCE_INVALID');
        }
    }

    public function assertCurrent(CanonicalFormRecord $currentForm, SubmissionContext $currentPlacement): void 
    {
        if (!$currentForm->present || $currentForm->state !== 'active' || $currentForm->id !== $currentPlacement->formId || $currentForm->revision !== $currentPlacement->formRevision
            || !hash_equals(hash('sha256', $currentForm->definitionJson), $currentPlacement->definitionDigest)) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }
    }
}