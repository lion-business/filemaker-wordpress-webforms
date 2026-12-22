<?php

declare(strict_types=1);

namespace FileMakerForms\Presentation;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\PlacementOverrides;
use FileMakerForms\Submission\LocalSubmissionEndpoints;
use WP_HTML_Tag_Processor;

defined('ABSPATH') || exit;

final class CanonicalLiveForm
{
    /** @param array<string, mixed> $credentials */
    public function render(ResolvedCanonicalPlacement $placement, string $locale, array $credentials): string 
    {
        $context = $credentials['context'] ?? null;
        $nonce = $credentials['nonce'] ?? null;

        if (!is_string($context) || $context === '' || strlen($context) > 4096 || !is_string($nonce) || $nonce === '' || strlen($nonce) > 128) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        $request = wp_generate_uuid4();

        if (!CanonicalFormRecord::isUuid($request)) {
            throw new ContractViolation('SUBMISSION_UNAVAILABLE');
        }

        $html = (new CanonicalFormRenderer())->render($placement, $locale, __('Complete the fields, then submit your answers.', 'filemaker-forms'));
        $scan = new WP_HTML_Tag_Processor($html);
        $buttons = 0;

        while ($scan->next_tag()) {
            $tag = $scan->get_tag();

            if (in_array($tag, ['INPUT', 'SELECT', 'TEXTAREA', 'BUTTON', 'FIELDSET'], true)) {
                $scan->remove_attribute('disabled');
            }

            if ($tag === 'BUTTON') {
                $scan->set_attribute('type', 'submit');
                $buttons++;
            }
        }

        $body = $scan->get_updated_html();

        if ($buttons === 0) {
            $body .= '<button type="submit" class="filemaker-submit__button">'.esc_html__('Submit', 'filemaker-forms').'</button>';
        }

        $attributes = $placement->block['attrs'] ?? [];
        PlacementOverrides::validateFormAttributes($attributes);

        if (($attributes['honeypotEnabled'] ?? true) === true) {
            $trapId = 'fm-'.$request.'-honeypot';
            $trapLabel = $attributes['honeypotLabel'] ?? '';

            if ($trapLabel === '') {
                $trapLabel = __('Leave this field empty', 'filemaker-forms');
            }

            $honeypot = '<div class="filemaker-honeypot" aria-hidden="true"><label for="'.esc_attr($trapId).'">'.esc_html($trapLabel).'</label>
                <input id="'.esc_attr($trapId).'" type="text" name="fm_honeypot" value="" tabindex="-1" autocomplete="off"></div>';
        } else {
            $honeypot = '<input type="hidden" name="fm_honeypot" value="">';
        }

        $metadata = ['action' => 'filemaker_form_submit_v2', 'fm_request_id' => $request, 'fm_context' => $context, '_wpnonce' => $nonce];
        $hidden = '';

        foreach ($metadata as $name => $value) {
            $hidden .= '<input type="hidden" name="'.esc_attr($name).'" value="'.esc_attr($value).'">';
        }

        return '<form method="post" accept-charset="UTF-8" action="'.esc_url(LocalSubmissionEndpoints::url('submit', $placement->context->pageId, $placement->context->placementId)).'">'.$hidden.$honeypot.$body.'</form>';
    }
}