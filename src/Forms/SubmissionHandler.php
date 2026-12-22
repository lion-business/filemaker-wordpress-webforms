<?php

namespace FileMakerForms\Forms;

use FileMakerForms\FileMaker\Client;
use FileMakerForms\Forms\Validators\SubmissionFieldMultiplicityValidator;
use FileMakerForms\Forms\Validators\SubmissionOptionValidator;
use FileMakerForms\Forms\Validators\SubmissionSignatureValidator;
use FileMakerForms\Forms\Validators\SubmissionValueValidator;
use RuntimeException;
use Throwable;

defined('ABSPATH') || exit;


class SubmissionHandler
{
    private const RATE_LIMIT_WINDOW = 300;
    private const RATE_LIMIT_MAX = 10;
    private const MAX_FIELDS = 200;
    private const MAX_FIELD_BYTES = 20000;
    private const MAX_CHECKBOX_VALUES = 100;


    public function register(): void
    {
        add_action('admin_post_filemaker_form_submit', [$this, 'handle']);
        add_action('admin_post_nopriv_filemaker_form_submit', [$this, 'handle']);
    }

    public function handle(): void
    {
        $redirect = wp_get_referer() ?: home_url('/');
        $formId = isset($_POST['fm_form_id']) ? absint($_POST['fm_form_id']) : 0;
        $instanceId = '';
        $instanceVerified = false;
        $resultInstanceId = '';

        try {
            $this->assertPostRequest();
            $this->assertSameOriginWhenProvided();
            $this->assertHoneypotEmpty();

            if ($formId <= 0) {
                throw new RuntimeException('Invalid form identifier.');
            }

            $repository = new FormRepository();
            $form = $repository->findById($formId);

            if (!$form) {
                throw new RuntimeException('The FileMaker form no longer exists.');
            }

            $this->verifyNonce($form->id);
            
            $resultInstanceId = $this->recoverResultInstance($form);
            $instanceId = $this->verifyInstance($form);
            $instanceVerified = true;
            $fieldKeys = $this->verifiedFieldKeys($form);

            $this->assertNoDuplicateScalarFields($form, $fieldKeys);
            $this->enforceRateLimit($form);

            $values = $this->collectValues($form, $fieldKeys);
            $payload = [
                'schema_version' => $form->schemaVersion,
                'filemaker_id' => $form->filemakerId,
                'form_key' => $form->key,
                'form_name' => $form->name,
                'form_version' => $form->version,
                'form_instance' => $instanceId,
                'fields' => $fieldKeys,
                'values' => $values,
                'submitted_at' => gmdate('c')
            ];

            $sourceUrl = wp_get_referer();

            if (is_string($sourceUrl) && $sourceUrl !== '') {
                $payload['source_url'] = esc_url_raw($sourceUrl);
            }

            $payloadJson = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (!is_string($payloadJson)) {
                throw new RuntimeException('Unable to encode the submission payload.');
            }

            $payloadField = trim((string) get_option('filemaker_forms_submission_payload_field', ''));

            if ($payloadField === '') {
                throw new RuntimeException('The FileMaker JSON payload field is not configured.');
            }

            $fileMakerResponse = (new Client())->createSubmission([$payloadField => $payloadJson]);

            (new FileMakerSubmissionResult())->assertAccepted($fileMakerResponse);

            $this->redirect($redirect, 'success', $form->id, $resultInstanceId !== '' ? $resultInstanceId : $instanceId);

        } catch (FileMakerRejectedException $e) {
            error_log("[FileMaker Forms] Submission rejected by FileMaker [{$e->fileMakerCode()}]: {$e->getMessage()}");

            $this->redirect($redirect, 'rejected', $formId, $resultInstanceId !== '' ? $resultInstanceId : ($instanceVerified ? $instanceId : ''));
        } catch (Throwable $e) {
            error_log("[FileMaker Forms] Submission failed: {$e->getMessage()}");

            $this->redirect($redirect, 'error', $formId, $resultInstanceId !== '' ? $resultInstanceId : ($instanceVerified ? $instanceId : ''));
        }
    }

    private function assertPostRequest(): void
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? ''));

        if ($method !== 'POST') {
            throw new RuntimeException('Invalid request method.');
        }
    }

    private function verifyNonce(int $formId): void 
    {
        $raw = $_POST['_wpnonce'] ?? '';

        if (!is_string($raw)) {
            throw new RuntimeException('Invalid CSRF token.');
        }

        $nonce = sanitize_text_field(wp_unslash($raw));

        if ($nonce === '' || !wp_verify_nonce($nonce, "filemaker_form_submit_$formId")) {
            throw new RuntimeException('Invalid or expired CSRF token.');
        }
    }

    private function verifyInstance(Form $form): string 
    {
        $rawInstance = $_POST['fm_form_instance'] ?? '';
        $rawSignature = $_POST['fm_form_instance_sig'] ?? '';
    
        if (!is_string($rawInstance) || !is_string($rawSignature)) {
            throw new RuntimeException('Invalid form instance metadata.');
        }

        return (new SubmissionSignatureValidator(wp_salt('nonce')))->verifyInstance($form, wp_unslash($rawInstance), wp_unslash($rawSignature));
    }

    private function verifiedFieldKeys(Form $form): array 
    {
        $rawFields = $_POST['fm_fields'] ?? '';
        $rawSignature = $_POST['fm_fields_signature'] ?? '';

        if (!is_string($rawFields) || !is_string($rawSignature)) {
            throw new RuntimeException('Invalid form field metadata.');
        }

        return (new SubmissionSignatureValidator(wp_salt('nonce')))->verifiedFieldKeys($form, wp_unslash($rawFields), wp_unslash($rawSignature));
    }

    private function collectValues(Form $form, array $fieldKeys): array 
    {
        $values = [];

        foreach ($fieldKeys as $key) {
            $input = $form->inputByKey($key);

            if (!$input) {
                throw new RuntimeException('Unknown FileMaker input.');
            }

            $type = sanitize_key((string) ($input['type'] ?? 'text'));

            if ($type === 'file') {
                throw new RuntimeException('File uploads are not supported yet.');
            }

            if ($type === 'hidden') {
                $values[$key] = (new SubmissionHiddenValueResolver())->resolve($input);
                continue;
            }

            $raw = $_POST[$key] ?? null;
            $value = $this->sanitizeValue($raw, $type);
            $value = (new SubmissionOptionValidator())->validate($value, $input, $type);

            (new SubmissionValueValidator())->validate($value, $input, $type);

            $values[$key] = $value;
        }

        return $values;
    }

    private function sanitizeValue(mixed $value, string $type): mixed 
    {
        if (is_array($value)) {
            if (count($value) > self::MAX_CHECKBOX_VALUES) {
                throw new RuntimeException('Too many values submitted for one field.');
            }

            return array_values(array_map(function ($item): string {
                if (!is_scalar($item)) {
                    throw new RuntimeException('Invalid submitted value.');
                }
                
                $item = wp_unslash((string) $item);
                $this->assertFieldSize($item);
                
                return sanitize_text_field($item);
            }, $value));
        }

        if ($value === null) {
            return '';
        }

        if (!is_scalar($value)) {
            throw new RuntimeException('Invalid submitted value.');
        }

        $value = wp_unslash((string) $value);
        $this->assertFieldSize($value);

        if ($type === 'textarea') {
            return sanitize_textarea_field($value);
        }

        return sanitize_text_field($value);
    }

    private function assertHoneypotEmpty(): void
    {
        $raw = $_POST['fm_company_website'] ?? '';

        if (is_array($raw)) {
            throw new RuntimeException('Automated submission rejected.');
        }

        $value = trim(wp_unslash((string) $raw));

        if ($value !== '') {
            throw new RuntimeException('Automated submission rejected.');
        }
    }

    private function assertSameOriginWhenProvided(): void
    {
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? trim((string) $_SERVER['HTTP_ORIGIN']) : '';

        if ($origin === '') {
            return;
        }

        $originScheme = wp_parse_url($origin, PHP_URL_SCHEME);
        $originHost = wp_parse_url($origin, PHP_URL_HOST);
        $originPort = wp_parse_url($origin, PHP_URL_PORT);
        $site = wp_parse_url(home_url('/'));

        if (!is_array($site)) {
            throw new RuntimeException('Unable to validate request origin.');
        }

        $siteScheme = $site['scheme'] ?? '';
        $siteHost = $site['host'] ?? '';
        $sitePort = $site['port'] ?? null;

        if (!is_string($originScheme) || !is_string($originHost) || strcasecmp($originScheme, (string) $siteScheme) !== 0
            || strcasecmp($originHost, (string) $siteHost) !== 0 || ($originPort !== null && (int) $originPort !== (int) $sitePort)) {
            throw new RuntimeException('Cross-origin form submission rejected.');
        }
    }

    private function enforceRateLimit(Form $form): void 
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
        $userAgent = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $policy = new SubmissionRateLimitPolicy(wp_salt('auth'));
        $key = $policy->key($form->id, $ip, $userAgent);
        $attempts = (int) get_transient($key);

        $policy->assertAllowed($attempts);

        set_transient($key, $policy->nextAttempts($attempts), $policy->windowSeconds());
    }

    private function assertFieldSize(string $value): void 
    {
        if (strlen($value) > self::MAX_FIELD_BYTES) {
            throw new RuntimeException('Submitted field is too large.');
        }
    }

    private function redirect(string $url, string $status, int $formId, string $instanceId = ''): void 
    {
        $url = remove_query_arg(['fm_form_status', 'fm_form_id', 'fm_form_instance', 'fm_form_instance_sig'], $url);
        $args = ['fm_form_status' => $status, 'fm_form_id' => $formId];

        if ($instanceId !== '') {
            $instanceSignature = hash_hmac('sha256', "$formId|$instanceId", wp_salt('nonce'));
            $args['fm_form_instance'] = $instanceId;
            $args['fm_form_instance_sig'] = $instanceSignature;
        }

        $url = add_query_arg($args, $url);
        
        wp_safe_redirect( $url);

        exit;
    }

    private function assertNoDuplicateScalarFields(Form $form, array $fieldKeys): void 
    {
        $contentType = strtolower(trim(explode(';', (string) ($_SERVER['CONTENT_TYPE'] ?? ''), 2)[0]));

        if ($contentType !== 'application/x-www-form-urlencoded') {
            throw new RuntimeException('Unsupported form encoding.');
        }

        $rawBody = file_get_contents('php://input');

        if (!is_string($rawBody)) {
            throw new RuntimeException('Unable to inspect submitted form data.');
        }

        (new SubmissionFieldMultiplicityValidator())->assertValid($rawBody, $form, $fieldKeys);
    }

    private function recoverResultInstance(Form $form): string 
    {
        $rawInstance = $_POST['fm_result_instance'] ?? '';
        $rawSignature = $_POST['fm_result_instance_sig'] ?? '';

        if (!is_string($rawInstance) || !is_string($rawSignature)) {
            return '';
        }

        try {
            return (new SubmissionSignatureValidator(wp_salt('nonce')))->verifyResultInstance($form, wp_unslash($rawInstance), wp_unslash($rawSignature));
        } catch (Throwable) {
            return '';
        }
    }
}