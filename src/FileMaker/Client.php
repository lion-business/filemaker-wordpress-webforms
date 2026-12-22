<?php

namespace FileMakerForms\FileMaker;

use JsonException;
use RuntimeException;
use WP_Error;

defined('ABSPATH') || exit;

class Client
{
    private const API_VERSION = 'vLatest';
    private const TOKEN_TTL = 840;
    private string $serverUrl;
    private string $database;
    private string $username;
    private string $password;

    public function __construct()
    {
        $this->serverUrl = untrailingslashit(trim((string) get_option('filemaker_forms_server_url', '')));
        $this->database = trim((string) get_option('filemaker_forms_database', ''));
        $this->username = (string) get_option('filemaker_forms_username', '');
        $this->password = (string) get_option('filemaker_forms_password', '');
    }

    public function testConnection(): array
    {
        $this->assertConfiguration();
        $this->authenticate(true);

        return ['success' => true, 'database' => $this->database];
    }

    public function syncForms(): array
    {
        $layout = trim((string) get_option('filemaker_forms_api_layout', ''));
        $script = trim((string) get_option('filemaker_forms_sync_script', ''));

        if ($layout === '') {
            throw new RuntimeException(__('FileMaker sync layout is not configured.', 'filemaker-forms'));
        }

        if ($script === '') {
            throw new RuntimeException(__('FileMaker sync script is not configured.', 'filemaker-forms'));
        }

        $path = '/fmi/data/'.self::API_VERSION.'/databases/'.rawurlencode($this->database).'/layouts/'.rawurlencode($layout).'/script/'.rawurlencode($script);
        $response = $this->request('GET', $path);
        $scriptResult = $response['response']['scriptResult'] ?? null;

        if (!is_string($scriptResult) || trim($scriptResult) === '') {
            throw new RuntimeException(__('FileMaker sync script returned no result.', 'filemaker-forms'));
        }

        try {
            $data = json_decode($scriptResult, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(__('FileMaker sync script returned invalid JSON.', 'filemaker-forms'), 0, $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException(__('FileMaker sync script returned invalid JSON.', 'filemaker-forms'));
        }

        return $data;
    }

    public function createSubmission(array $fieldData): array 
    {
        $layout = trim((string) get_option('filemaker_forms_submission_layout', ''));
        $script = trim((string) get_option('filemaker_forms_submission_script', ''));

        if ($layout === '') {
            throw new RuntimeException('The FileMaker submission layout is not configured.');
        }

        if ($script === '') {
            throw new RuntimeException('The FileMaker submission script is not configured.');
        }

        return $this->request('POST', "/fmi/data/".self::API_VERSION."/databases/".rawurlencode($this->database)."/layouts/".rawurlencode($layout)."/records", [
            'fieldData' => $fieldData,
            'script'    => $script
        ]);
    }

    private function authenticate(bool $forceNew = false): string 
    {
        $this->assertConfiguration();
        $transientKey = $this->getTokenTransientKey();

        if (!$forceNew) {
            $cachedToken = get_transient($transientKey);

            if (is_string($cachedToken) && $cachedToken !== '') {
                return $cachedToken;
            }
        } else {
            delete_transient($transientKey);
        }

        $path = '/fmi/data/'.self::API_VERSION.'/databases/'.rawurlencode($this->database).'/sessions';

        $response = $this->httpRequest($this->buildUrl($path), [
            'method' => 'POST',
            'timeout' => 30,
            'redirection' => 0,
            'sslverify' => true,
            'headers' => [
                'Authorization' => 'Basic '.base64_encode("{$this->username}:{$this->password}"),
                'Content-Type' => 'application/json',
                'Accept' => 'application/json'
            ],
            'body' => '{}'
        ]);

        if (is_wp_error($response)) {
            throw new RuntimeException(__('Unable to connect to FileMaker Server.', 'filemaker-forms').' '.$response->get_error_message());
        }

        $data = $this->parseResponse($response, __('FileMaker authentication failed.', 'filemaker-forms'));
        
        $token = $data['response']['token'] ?? wp_remote_retrieve_header($response, 'x-fm-data-access-token');
        if (!is_string($token) || $token === '') {
            throw new RuntimeException(__('FileMaker authentication returned no session token.', 'filemaker-forms'));
        }

        $this->cacheToken($transientKey, $token);

        return $token;
    }

    private function request(string $method, string $path, ?array $body = null, bool $retry = true): array 
    {
        $token = $this->authenticate();

        $args = [
            'method' => strtoupper($method),
            'timeout' => 30,
            'redirection' => 0,
            'sslverify' => true,
            'headers' => [
                'Authorization' => "Bearer {$token}",
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ]
        ];

        if ($body !== null) {
            $encodedBody = wp_json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            if (!is_string($encodedBody)) {
                throw new RuntimeException(__('Unable to encode the FileMaker API request.', 'filemaker-forms'));
            }

            $args['body'] = $encodedBody;
        }

        $response = $this->httpRequest($this->buildUrl($path), $args);

        if (is_wp_error($response)) {
            throw new RuntimeException(__('FileMaker API request failed.', 'filemaker-forms').' '.$response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status === 401 && $retry) {
            delete_transient($this->getTokenTransientKey());

            return $this->request($method, $path, $body, false);
        }

        $data = $this->parseResponse($response, __('FileMaker API request failed.', 'filemaker-forms'));
        
        $this->assertScriptSuccess($data);

        $this->cacheToken($this->getTokenTransientKey(), $token);

        return $data;
    }

    private function parseResponse(array $response, string $errorPrefix): array 
    {
        $status = (int) wp_remote_retrieve_response_code($response);
        $rawBody = (string) wp_remote_retrieve_body($response);

        try {
            $data = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("$errorPrefix HTTP $status.", 0, $e);
            }

            throw new RuntimeException(__('FileMaker API returned invalid JSON.', 'filemaker-forms'), 0, $e);
        }

        if (!is_array($data)) {
            throw new RuntimeException(__('FileMaker API returned invalid JSON.', 'filemaker-forms'));
        }

        $apiCode = isset($data['messages'][0]['code']) ? (string) $data['messages'][0]['code'] : '';
        if ($apiCode === '') {
            throw new RuntimeException(__('FileMaker API response did not contain a status code.', 'filemaker-forms'));
        }

        if ($status < 200 || $status >= 300 || $apiCode !== '0') {
            throw new RuntimeException($this->formatApiError($errorPrefix, $status, $data));
        }

        return $data;
    }

    private function assertScriptSuccess(array $data): void 
    {
        if (!array_key_exists('scriptError', $data['response'] ?? [])) {
            return;
        }

        $scriptError = (string) $data['response']['scriptError'];
        if ($scriptError === '0') {
            return;
        }

        throw new RuntimeException(__('The FileMaker script returned an error.', 'filemaker-forms')." $scriptError.");
    }

    private function httpRequest(string $url, array $args): array|WP_Error 
    {
    
        $configured = wp_parse_url($this->serverUrl);
        $requested = wp_parse_url($url);

        if (!is_array($configured) || !is_array($requested)) {
            return new WP_Error('filemaker_invalid_url', __('Invalid FileMaker Server URL.', 'filemaker-forms'));
        }

        $configuredScheme = strtolower((string) ($configured['scheme'] ?? ''));
        $requestedScheme = strtolower((string) ($requested['scheme'] ?? ''));
        $configuredHost = strtolower((string) ($configured['host'] ?? ''));
        $requestedHost = strtolower((string) ($requested['host'] ?? ''));
        $configuredPort = isset($configured['port']) ? (int) $configured['port'] : null;
        $requestedPort = isset($requested['port']) ? (int) $requested['port'] : null;

        if ($configuredScheme !== 'https' || $requestedScheme !== 'https') {
            return new WP_Error('filemaker_invalid_scheme', __('FileMaker connections must use HTTPS.', 'filemaker-forms'));
        }
    
        if ($configuredHost === '' || $requestedHost !== $configuredHost || $requestedPort !== $configuredPort) {
            return new WP_Error('filemaker_host_mismatch', __('The FileMaker API request does not match the configured server.', 'filemaker-forms'));
        }

    
        $args['redirection'] = 0;
    
        return wp_remote_request($url, $args);
    }

    private function assertConfiguration(): void
    {
        if ($this->serverUrl === '') {
            throw new RuntimeException(__('FileMaker server URL is not configured.', 'filemaker-forms'));
        }

        if ($this->database === '') {
            throw new RuntimeException(__('FileMaker database is not configured.', 'filemaker-forms'));
        }

        if ($this->username === '') {
            throw new RuntimeException(__('FileMaker username is not configured.', 'filemaker-forms'));
        }

        if ($this->password === '') {
            throw new RuntimeException(__('FileMaker password is not configured.', 'filemaker-forms'));
        }
    }

    private function buildUrl(string $path ): string 
    {
        $this->assertConfiguration();

        if ($path === '' || $path[0] !== '/') {
            throw new RuntimeException(__('Invalid FileMaker API path.', 'filemaker-forms'));
        }

        return$this->serverUrl.$path;
    }

    private function getTokenTransientKey(): string
    {
        $fingerprint = hash_hmac('sha256', $this->serverUrl.'|'.$this->database.'|'.$this->username.'|'.$this->password,  wp_salt('auth'));

        return'filemaker_forms_token_'.substr($fingerprint, 0, 40);
    }

    private function cacheToken(string $key, string $token): void 
    {
        set_transient($key, $token, self::TOKEN_TTL);
    }

    private function formatApiError(string $prefix, int $status, array $data): string 
    {
        $code = isset($data['messages'][0]['code']) ? (string) $data['messages'][0]['code'] : '';
        $message = isset($data['messages'][0]['message']) && is_string($data['messages'][0]['message']) ? trim($data['messages'][0]['message']) : '';

        if ($message !== '') {
            $details = 'FileMaker';

            if ($code !== '') {
                $details .= ' [' . $code . ']';
            }

            return "$prefix $details: $message";
        }

        return "$prefix HTTP $status.";
    }
}