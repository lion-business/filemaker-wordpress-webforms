<?php

use FileMakerForms\Forms\FormRepository;
use FileMakerForms\Forms\Validators\SubmissionSignatureValidator;

defined('ABSPATH') || exit;

$rawFormAttributes = isset($block) && $block instanceof WP_Block ? ($block->parsed_block['attrs'] ?? []) : $attributes;

if ((is_array($rawFormAttributes) && array_key_exists('canonicalFormId', $rawFormAttributes) && $rawFormAttributes['canonicalFormId'] !== '')
    || (array_key_exists('canonicalFormId', $attributes) && $attributes['canonicalFormId'] !== '')) {
    return;
}

$formId = isset($attributes['formId']) ? absint($attributes['formId']) : 0;

if ($formId <= 0) {
    return;
}

$repository = new FormRepository();
$form = $repository->findById($formId);

if (!$form) {
    return;
}

$collectFieldKeys = function (array $blocks) use (&$collectFieldKeys): array {
    $keys = [];
    
    foreach ($blocks as $innerBlock) {
        if (!is_array($innerBlock)) {
            continue;
        }
        
        $blockName = (string) ($innerBlock['blockName'] ?? '');
        $innerAttributes = is_array($innerBlock['attrs'] ?? null) ? $innerBlock['attrs'] : [];
        
        if ($blockName === 'filemaker/input') {
            $key = isset($innerAttributes['inputKey']) && is_scalar($innerAttributes['inputKey']) ? trim((string) $innerAttributes['inputKey']) : '';
            
            if ($key !== '') {
                $keys[] = $key;
            }
        }
        
        $children = is_array($innerBlock['innerBlocks'] ?? null) ? $innerBlock['innerBlocks'] : [];
        
        if ($children !== []) {
            $keys = array_merge($keys, $collectFieldKeys($children));
        }
    }

    return $keys;
};

$fieldKeys = [];

if (isset($block) && $block instanceof WP_Block) {
    $parsedChildren = is_array($block->parsed_block['innerBlocks'] ?? null) ? $block->parsed_block['innerBlocks'] : [];
    $fieldKeys = $collectFieldKeys($parsedChildren);
}

$fieldKeys = array_values(array_unique(array_filter($fieldKeys, function (string $key) use ($form): bool {
    $input = $form->inputByKey($key);
    
    if (!$input) {
        return false;
    }
    
    $type = sanitize_key((string) ($input['type'] ?? 'text'));

    return $type !== 'file';
})));

$fieldsJson = wp_json_encode($fieldKeys, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

if (!is_string($fieldsJson)) {
    return;
}

$fieldsSignature =hash_hmac('sha256', "$form->id|$fieldsJson", wp_salt('nonce'));

global $filemaker_forms_instance_counters;

if (!isset($filemaker_forms_instance_counters) || !is_array($filemaker_forms_instance_counters)) {
    $filemaker_forms_instance_counters = [];
}

$postId = (int) get_the_ID();
$counterKey = "$postId:$form->id";
$instanceNumber = (int) ($filemaker_forms_instance_counters[$counterKey] ?? 0) + 1;
$filemaker_forms_instance_counters[$counterKey] = $instanceNumber;
$instanceId = substr(hash_hmac('sha256', "$postId|$form->id|$instanceNumber", wp_salt('nonce')), 0, 24);
$instanceSignature = hash_hmac('sha256', "$form->id|$instanceId", wp_salt('nonce'));
$resultInstanceSignature =(new SubmissionSignatureValidator(wp_salt('nonce')))->signResultInstance($form, $instanceId);

$resultDisplay = isset($attributes['resultDisplay']) && is_scalar($attributes['resultDisplay']) ? sanitize_key((string) $attributes['resultDisplay']) : 'inline';

if (!in_array($resultDisplay, ['inline', 'overlay', 'none'], true)) {
    $resultDisplay = 'inline';
}

$successMessage = isset($attributes['successMessage']) && is_scalar($attributes['successMessage']) ? sanitize_text_field((string) $attributes['successMessage']): '';
$rejectedMessage = isset($attributes['rejectedMessage']) && is_scalar($attributes['rejectedMessage']) ? sanitize_text_field((string) $attributes['rejectedMessage']) : '';
$errorMessage = isset($attributes['errorMessage']) && is_scalar($attributes['errorMessage']) ? sanitize_text_field((string) $attributes['errorMessage']) : '';

if ($successMessage === '') {
    $successMessage = 'Merci. Votre demande a bien été envoyée.';
}

if ($rejectedMessage === '') {
    $rejectedMessage = 'Votre demande n’a pas pu être acceptée. Veuillez vérifier les informations saisies.';
}

if ($errorMessage === '') {
    $errorMessage = 'Une erreur technique est survenue. Veuillez réessayer plus tard.';
}

$status = isset($_GET['fm_form_status']) && is_string($_GET['fm_form_status']) ? sanitize_key(wp_unslash($_GET['fm_form_status'])) : '';
$statusFormId = isset($_GET['fm_form_id']) ? absint($_GET['fm_form_id']) : 0;
$statusInstance = isset($_GET['fm_form_instance']) && is_string($_GET['fm_form_instance']) ? sanitize_text_field(wp_unslash($_GET['fm_form_instance'])) : '';
$statusInstanceSignature = isset($_GET['fm_form_instance_sig']) && is_string($_GET['fm_form_instance_sig']) ? sanitize_text_field(wp_unslash($_GET['fm_form_instance_sig'])) : '';
$expectedStatusSignature = hash_hmac('sha256', "{$form->id}|$statusInstance", wp_salt('nonce'));
$validStatusInstance = $statusInstance !== '' && $statusInstance === $instanceId && preg_match('/^[a-f0-9]{64}$/', $statusInstanceSignature) === 1 && hash_equals($expectedStatusSignature, $statusInstanceSignature);

$showResult = $statusFormId === $form->id && $validStatusInstance && in_array($status, ['success', 'rejected', 'error'], true);

switch ($status) {
    case 'success':
        $resultMessage = $successMessage;
        $resultTitle = 'Merci';
    break;
    case 'rejected':
        $resultMessage = $rejectedMessage;
        $resultTitle = 'Demande non acceptée';
    break;
    default:
        $resultMessage = $errorMessage;
        $resultTitle = 'Erreur technique';
    break;
}

$overlayTitleId = "filemaker-result-title-$instanceId";
$wrapperAttributes = get_block_wrapper_attributes(['class' => 'filemaker-form', 'data-filemaker-form-instance' => $instanceId]);

if ($showResult && $resultDisplay === 'inline'):?>
    <div class="filemaker-form__result filemaker-form__result--<?= esc_attr($status); ?>" role="<?= $status === 'success' ? 'status' : 'alert'; ?>"><?= esc_html($resultMessage); ?></div>
<?php
endif;
if ($showResult && $resultDisplay === 'overlay'):?>
    <div class="filemaker-result-overlay filemaker-result-overlay--<?= esc_attr($status); ?>" data-filemaker-result-overlay data-filemaker-form-instance="<?= esc_attr($instanceId); ?>">
        <div class="filemaker-result-overlay__dialog" role="dialog" aria-modal="true" aria-labelledby="<?= esc_attr($overlayTitleId); ?>">
            <h2 id="<?= esc_attr($overlayTitleId); ?>" class="filemaker-result-overlay__title"><?= esc_html($resultTitle); ?></h2>
            <p class="filemaker-result-overlay__message"><?= esc_html($resultMessage); ?></p>
            <button type="button" class="filemaker-result-overlay__close" data-filemaker-result-close>Fermer</button>
        </div>
    </div>
<?php
endif;
?>
<form method="post" action="<?= esc_url(admin_url('admin-post.php')); ?>" <?= $wrapperAttributes; ?>>
    <input type="hidden" name="action" value="filemaker_form_submit">
    <input type="hidden" name="fm_form_id" value="<?= esc_attr((string) $form->id); ?>">
    <input type="hidden" name="fm_fields" value="<?= esc_attr($fieldsJson); ?>">
    <input type="hidden" name="fm_fields_signature" value="<?= esc_attr($fieldsSignature); ?>">
    <input type="hidden" name="fm_form_instance" value="<?= esc_attr($instanceId); ?>">
    <input type="hidden" name="fm_form_instance_sig" value="<?= esc_attr($instanceSignature); ?>">
    <input type="hidden" name="fm_result_instance" value="<?= esc_attr($instanceId); ?>">
    <input type="hidden" name="fm_result_instance_sig" value="<?= esc_attr($resultInstanceSignature); ?>">
    <?php
    wp_nonce_field("filemaker_form_submit_$form->id");
    ?>
    <div class="filemaker-form__honeypot" aria-hidden="true" style="position:absolute !important; left:-10000px !important; top:auto !important; width:1px !important; height:1px !important; overflow:hidden !important;">
        <label>Site internet<input type="text" name="fm_company_website" value="" tabindex="-1" autocomplete="off"></label>
    </div>
    <?= $content; ?>
</form>