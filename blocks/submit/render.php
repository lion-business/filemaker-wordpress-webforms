<?php

defined('ABSPATH') || exit;

$canonicalContext = isset($block->context) && is_array($block->context) ? $block->context : [];
if (array_key_exists('filemaker/canonicalFormId', $canonicalContext) && $canonicalContext['filemaker/canonicalFormId'] !== '') {
    return;
}

$formId = isset($block->context['filemaker/formId']) ? absint($block->context['filemaker/formId']) : 0;
if ($formId <= 0) {
    return;
}

$label = isset($attributes['label']) && is_scalar($attributes['label']) ? sanitize_text_field((string) $attributes['label']) : 'Envoyer';
if ($label === '') {
    $label = 'Envoyer';
}

$alignment = isset($attributes['alignment']) ? sanitize_key((string) $attributes['alignment']) : 'left';

if (!in_array($alignment, ['left', 'center', 'right'], true)) {
    $alignment = 'left';
}

$fullWidth = !empty($attributes['fullWidth']);
$classes = [ 'filemaker-submit', 'filemaker-submit--'.$alignment];

if ($fullWidth) {
    $classes[] = 'filemaker-submit--full';
}

$wrapperAttributes = get_block_wrapper_attributes(['class' => implode(' ', $classes)]);
?>

<div <?= $wrapperAttributes; ?>>
    <button type="submit" class="filemaker-submit__button"><?= esc_html($label); ?></button>
</div>