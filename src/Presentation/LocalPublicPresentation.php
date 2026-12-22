<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use Closure;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Catalogue\CatalogueTables;
use FileMakerForms\Submission\FileMakerDeliveryService;
use FileMakerForms\Submission\LocalInboxEligibility;
use FileMakerForms\Submission\LocalSubmissionEndpoints;
use FileMakerForms\Submission\LocalSubmissionRoute;
use Throwable;

defined('ABSPATH') || exit;

final class LocalPublicPresentation
{
    /** @param (Closure(int): ?LocalSubmissionRoute)|null $route */
    public function __construct(private readonly ?Closure $route = null)
    {}

    public function render(ResolvedCanonicalPlacement $placement, string $locale): string
    {
        $renderer = new CanonicalFormRenderer();
        $db = null;
        $available = false;
        $message = PlacementReturn::message($placement);

        try {
            if (is_ssl()) {
                if ($this->route !== null) {
                    $route = ($this->route)($placement->context->siteId);
                    $available = $route !== null && $route->siteId === $placement->context->siteId;

                } else {
                    global $wpdb;

                    $db = new CatalogueConnection();

                    (new FileMakerDeliveryService($db, new CatalogueTables($wpdb->prefix), wp_salt('auth')))->target($placement->context->siteId, $placement->form);

                    $available = true;
                }

                if ($available) {
                    (new LocalInboxEligibility())->validate($placement->form);
                }
            }
        } catch (Throwable) {
            $available = false;

        } finally {
            $db?->close();

        }

        wp_enqueue_script('filemaker-forms-public');

        $html = $renderer->render($placement, $locale, $available ? __('Preparing form…', 'filemaker-forms') : null, true);
        $result = $message === null ? '' : '<p role="status" data-fm-result="1">'.esc_html($message).'</p>';
        $id = 'fm-placement-'.$placement->context->placementId;

        if (!$available) {
            return '<div id="'.esc_attr($id).'">'.$result.$html.'</div>';
        }

        $url = LocalSubmissionEndpoints::url('prepare', $placement->context->pageId, $placement->context->placementId);

        return '<div id="'.esc_attr($id).'" data-fm-auto-form data-fm-prepare-url="'.esc_url($url).'" aria-busy="true">'.$result.'<div data-fm-form-content>'.$html.'</div>
            <p data-fm-form-error role="alert" hidden>'.esc_html__('The form could not be prepared. Please try again.', 'filemaker-forms').'</p>
            <button type="button" class="button" data-fm-form-retry hidden>'.esc_html__('Retry', 'filemaker-forms').'</button><noscript>
            <p>'.esc_html__('Enable JavaScript to complete this form.', 'filemaker-forms').'</p></noscript></div>';
    }
}