<?php

use FileMakerForms\Forms\FormRepository;
use FileMakerForms\Forms\InputRenderer;

defined('ABSPATH') || exit;

$canonicalContext = isset($block->context) && is_array($block->context) ? $block->context : [];
if (array_key_exists('filemaker/canonicalFormId', $canonicalContext) && $canonicalContext['filemaker/canonicalFormId'] !== '') {
    return;
}

$formId = isset($block->context['filemaker/formId']) ? absint($block->context['filemaker/formId']): 0;
$inputKey = isset($attributes['inputKey']) && is_scalar($attributes['inputKey']) ? trim((string) $attributes['inputKey']) : '';
$showLabel = !array_key_exists('showLabel', $attributes) || (bool) $attributes['showLabel'];

if ($formId <= 0 || $inputKey === '') {
    return;
}

$repository = new FormRepository();
$form = $repository->findById($formId);

if (!$form) {
    return;
}

$input = $form->inputByKey($inputKey);

if (!$input) {
    return;
}

$inputType = sanitize_key((string) ($input['type'] ?? 'text'));

if ($inputType === 'file') {
    return;
}

$wrapperAttributes = get_block_wrapper_attributes(['class' => 'filemaker-input-block']);
$renderer = new InputRenderer();
?>

<div <?= $wrapperAttributes; ?>><?= $renderer->render($input, $form->id, $showLabel); ?></div>