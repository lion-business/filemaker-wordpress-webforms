<?php

declare(strict_types=1);

namespace FileMakerForms\Editor;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\FileMakerDeliveryService;
use Throwable;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined('ABSPATH') || exit;

final class EditorFormsRestController
{
    public const REST_NAMESPACE = 'filemaker-forms/v1';
    public const ROUTE = '/filemaker-forms/v1/editor/forms';
    /** @var Closure(): WordPressEditorCatalogue */
    private Closure $factory;

    /** @param (Closure(): WordPressEditorCatalogue)|null $factory */
    public function __construct(?Closure $factory = null)
    {
        $this->factory = $factory ?? static function(): WordPressEditorCatalogue {
            global $wpdb;

            return new WordPressEditorCatalogue(new CatalogueConnection(), new CatalogueTables($wpdb->prefix));
        };
    }

    public function register(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/editor/forms', ['methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'index'], 'permission_callback' => [$this, 'canEdit']]);
        register_rest_route(self::REST_NAMESPACE, '/editor/forms/(?P<form_id>[A-Za-z0-9-]+)', ['methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'show'], 'permission_callback' => [$this, 'canEdit']]);

        add_filter('rest_post_dispatch', [$this, 'privateResponse'], 10, 3);
    }

    public function canEdit(WP_REST_Request $request): bool|WP_Error
    {
        $postId = $this->positive($request->get_param('post_id'), PHP_INT_MAX);
        $post = $postId === null ? null : get_post($postId);

        if (!is_user_logged_in() || !$post instanceof WP_Post || !post_type_supports($post->post_type, 'editor') || !current_user_can('edit_post', $postId)) {
            return new WP_Error('fm_forms_editor_forbidden', __('You cannot access forms for this editor.', 'filemaker-forms'), ['status' => is_user_logged_in() ? 403 : 401]);
        }

        return true;
    }

    public function index(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $permission = $this->canEdit($request);

        if ($permission instanceof WP_Error) {
            return $permission;
        }

        $limit = $this->positive($request->get_param('per_page') ?? 20, WordPressEditorCatalogue::MAX_PAGE);
        $after = $request->get_param('after') ?? '';

        if ($limit === null || !is_string($after) || ($after !== '' && !CanonicalFormRecord::isUuid($after))) {
            return $this->invalidQuery();
        }

        try {
            $page = ($this->factory)()->page($after === '' ? null : $after, $limit);
            $projection = new EditorFormProjection();
            $items = [];
            $locale = get_user_locale();

            foreach ($page['records'] as $record) {
                $items[] = $projection->summary($record, $locale);
            }

            return new WP_REST_Response(['items' => $items, 'next_after' => $page['next']], 200);
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    public function show(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $permission = $this->canEdit($request);

        if ($permission instanceof WP_Error) {
            return $permission;
        }

        $id = $request->get_url_params()['form_id'] ?? null;

        if (!is_string($id) || !CanonicalFormRecord::isUuid($id)) {
            return $this->invalidQuery();
        }

        try {
            $record = ($this->factory)()->find($id);

            if ($record === null) {
                return new WP_Error('fm_forms_editor_not_found', __('The form is unavailable.', 'filemaker-forms'), ['status' => 404]);
            }

            $detail = (new EditorFormProjection())->detail($record, get_user_locale());
            $available = false;
            $reason = __('Activate this form before accepting submissions.', 'filemaker-forms');

            if ($record->state === 'active') {
                global $wpdb;

                $availabilityDb = null;

                try {
                    $availabilityDb = new CatalogueConnection();

                    (new FileMakerDeliveryService($availabilityDb, new CatalogueTables($wpdb->prefix), wp_salt('auth')))->target(get_current_blog_id(), $record);

                    $available = true;
                    $reason = '';

                } catch (Throwable) {
                    $reason = __('Configure a valid destination and check its field mapping.', 'filemaker-forms');

                } finally {
                    $availabilityDb?->close();

                }
            }

            return new WP_REST_Response([...$detail, 'submission_available' => $available, 'submission_reason' => $reason], 200);            
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    public function privateResponse(mixed $response, WP_REST_Server $server, WP_REST_Request $request): mixed 
    {
        $route = $request->get_route();

        if (($route === self::ROUTE || str_starts_with($route, self::ROUTE.'/')) && $response instanceof WP_REST_Response) {
            $response->header('Cache-Control', 'private, no-store, max-age=0, must-revalidate');
            $response->header('Vary', 'Cookie, Authorization, X-WP-Nonce', false);
        }

        return $response;
    }

    private function positive(mixed $value, int $max): ?int
    {
        if (is_string($value)) {
            if (preg_match('/^[1-9][0-9]{0,18}$/D', $value) !== 1) {
                return null;
            }

            $number = (int) $value;

            if ((string) $number !== $value) {
                return null;
            }

            $value = $number;
        }

        return is_int($value) && $value > 0 && $value <= $max ? $value : null;
    }

    private function invalidQuery(): WP_Error
    {
        return new WP_Error('fm_forms_editor_query_invalid', __('The editor request is invalid.', 'filemaker-forms'), ['status' => 400]);
    }

    private function failure(Throwable $error): WP_Error
    {
        if ($error instanceof ContractViolation && $error->reason === 'EDITOR_CATALOGUE_TOO_LARGE') {
            return new WP_Error('fm_forms_editor_too_large', __('The catalogue page is too large. Request fewer forms.', 'filemaker-forms'), ['status' => 413]);
        }

        return new WP_Error('fm_forms_editor_unavailable', __('Forms could not be loaded.', 'filemaker-forms'), ['status' => 503]);
    }
}