<?php

namespace FileMakerForms\Forms;

use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

class FormRestController
{
    private const NAMESPACE = 'filemaker-forms/v1';
    private FormRepository $repository;

    public function __construct()
    {
        $this->repository = new FormRepository();
    }

    public function register(): void
    {
        register_rest_route(self::NAMESPACE, '/forms', [
            'methods' => 'GET',
            'callback' => [$this, 'index'],
            'permission_callback' => [$this, 'canEdit']
        ]);

        register_rest_route(self::NAMESPACE, '/forms/(?P<form_id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'show'],
            'permission_callback' => [$this, 'canEdit'],
            'args' => [
                'form_id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                    'validate_callback' => fn($value) => absint($value) > 0                    
                ]
            ]
        ]);
    }

    public function canEdit(): bool
    {
        return current_user_can('edit_posts');
    }

    public function index():WP_REST_Response|WP_Error
    {
        try {
            $forms = $this->repository->all();
            $data = array_map(fn(Form $form) => $form->toSummaryArray(), $forms);

            return new WP_REST_Response($data, 200);

        } catch (\Throwable $e) {
            error_log("[FileMaker Forms] REST forms list failed: {$e->getMessage()}");

            return new WP_Error('filemaker_forms_rest_error', __('Unable to load FileMaker forms.', 'filemaker-forms'), ['status' => 500]);
        }
    }

    public function show(WP_REST_Request $request): WP_REST_Response|WP_Error 
    {
        $formId = absint($request->get_param('form_id'));

        if ($formId <= 0) {
            return new WP_Error('filemaker_forms_invalid_form', __('Invalid FileMaker form.', 'filemaker-forms'), ['status' => 400]);
        }

        try {
            $form = $this->repository->findById($formId);

            if (!$form) {
                return new WP_Error('filemaker_forms_form_not_found', __('FileMaker form not found.', 'filemaker-forms'), ['status' => 404]);
            }

            return new WP_REST_Response($form->toEditorArray(), 200);

        } catch (Throwable $e) {

            error_log("[FileMaker Forms] REST form load failed: {$e->getMessage()}");

            return new WP_Error('filemaker_forms_rest_error', __('Unable to load the FileMaker form.', 'filemaker-forms'), ['status' => 500]);
        }
    }
}