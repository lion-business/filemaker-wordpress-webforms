<?php

declare(strict_types=1);

use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Presentation\CanonicalFieldRenderer;
use FileMakerForms\Submission\CanonicalSubmittedValues;
use FileMakerForms\Submission\PublicSubmissionParser;

it('uses parser-compatible names and connects labels and help to controls', function(): void {
    $html = fieldRendererTest(['required' => true, 'help' => (object) ['en_US' => 'Helpful text']])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    $input = fieldRenderElement($html, '//input');
    $label = fieldRenderElement($html, '//label');
    $help = fieldRenderElement($html, '//p');

    expect($input->getAttribute('name'))->toBe('values[answer]');
    expect($label->getAttribute('for'))->toBe($input->getAttribute('id'));
    expect($input->getAttribute('aria-describedby'))->toBe($help->getAttribute('id'));
    expect($input->hasAttribute('required'))->toBeTrue();
    expect($input->hasAttribute('disabled'))->toBeTrue();
    expect(fieldRenderNodes($html, '//form | //script')->length)->toBe(0);
});

it('keeps a hidden label accessible and uses localized authored content', function(): void {
    $html = fieldRendererTest(['label' => (object) ['en_US' => 'Answer', 'fr_FR' => 'Réponse']], 'fr_FR')->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', showLabel: false);
    $label = fieldRenderElement($html, '//label');

    expect($label->getAttribute('class'))->toBe('screen-reader-text');
    expect($label->textContent)->toBe('Réponse');
    expect($label->getAttribute('for'))->toBe(fieldRenderElement($html, '//input')->getAttribute('id'));
});

it('preserves literal entity text and prevents hostile attributes or markup', function(): void {
    $value = '&amp; &quot; " onfocus="alert(1) <script>alert(2)</script>';
    $html = fieldRendererTest([
        'label' => (object) ['en_US' => $value],
        'help' => (object) ['en_US' => $value],
        'placeholder' => (object) ['en_US' => $value],
        'default' => $value
    ])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');

    $input = fieldRenderElement($html, '//input');

    expect($input->getAttribute('value'))->toBe($value);
    expect($input->getAttribute('placeholder'))->toBe($value);
    expect(fieldRenderElement($html, '//label')->textContent)->toBe($value);

    expect(fieldRenderNodes($html, '//script | //*[@onfocus or @onclick or @onerror]')->length)->toBe(0);
});

it('renders supported scalar types without coercing their identity', function(string $type, string $htmlType): void {
    $html = fieldRendererTest(['type' => $type])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');

    expect(fieldRenderElement($html, '//input')->getAttribute('type'))->toBe($htmlType);
})->with([
    ['text', 'text'],
    ['email', 'email'],
    ['phone', 'tel'],
    ['url', 'url'],
    ['number', 'number'],
    ['currency', 'text'],
    ['date', 'date'],
    ['datetime', 'datetime-local'],
    ['time', 'time'],
    ['password', 'password']
]);

it('preserves textarea values and prevents closing-tag injection', function(): void {
    $value = 'Text &amp; </textarea><script>alert(1)</script>';
    $html = fieldRendererTest(['type' => 'textarea', 'default' => $value])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');

    expect(fieldRenderElement($html, '//textarea')->textContent)->toBe($value);
    expect(fieldRenderNodes($html, '//script')->length)->toBe(0);
});

it('protects an authored leading textarea newline from HTML parser stripping', function(string $newline): void {
    $html = fieldRendererTest(['type' => 'textarea', 'default' => $newline.'First line'])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');

    expect($html)->toContain(">\n".$newline.'First line</textarea>');
})->with(["\n", "\r\n", "\r"]);

it('renders exact option values and selects only the configured default', function(): void {
    $value = '&amp; " <value>';
    $html = fieldRendererTest(['type' => 'select', 'default' => $value, 'options' => [
        (object) ['value' => $value, 'label' => (object) ['en_US' => '<Choice &amp;>']],
        (object) ['value' => '0', 'label' => (object) ['en_US' => 'Zero']]
    ]])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');

    $selected = fieldRenderNodes($html, '//option[@selected]');

    expect($selected->length)->toBe(1);
    expect($selected->item(0)->getAttribute('value'))->toBe($value);
    expect($selected->item(0)->textContent)->toBe('<Choice &amp;>');
});

it('uses fieldset legends and correct group-required behavior', function(string $type): void {
    $html = fieldRendererTest(['type' => $type, 'required' => true, 'default' => $type === 'checkbox' ? ['one'] : 'one', 'options' => [
        (object) ['value' => 'one', 'label' => (object) ['en_US' => 'One']],
        (object) ['value' => 'two', 'label' => (object) ['en_US' => 'Two']]
    ]])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');

    expect(fieldRenderNodes($html, '//fieldset/legend')->length)->toBe(1);
    expect(fieldRenderElement($html, '//legend')->textContent)->toContain('Required');
    expect(fieldRenderNodes($html, '//input[@checked]')->length)->toBe(1);
    expect(fieldRenderNodes($html, '//input[@required]')->length)->toBe($type === 'radio' ? 2 : 0);

    foreach (fieldRenderNodes($html, '//input') as $node) {
        expect($node->getAttribute('name'))->toBe($type === 'checkbox' ? 'values[answer][]' : 'values[answer]');
    }
})->with(['radio', 'checkbox']);

it('round-trips currency and checkbox controls through the existing submission parser and validator', function(string $type): void {
    $definition = sourceImportDefinition();
    $field = (object) ['key' => 'answer', 'type' => $type, 'label' => (object) ['en_US' => 'Answer']];

    if ($type === 'currency') {
        $field->default = '10.00';
    } else {
        $field->options = [
            (object) ['value' => '&amp;', 'label' => (object) ['en_US' => 'Entity']],
            (object) ['value' => '0', 'label' => (object) ['en_US' => 'Zero']]
        ];
        $field->default = ['&amp;', '0'];
    }

    $definition->fields = [$field];
    $record = editorProjectionRecord($definition, state: 'active');
    $renderer = new CanonicalFieldRenderer($record, 'en_US');
    $html = $renderer->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', disabled: false);
    $pairs = [];
    $query = $type === 'checkbox' ? '//input[@checked]' : '//input';

    foreach (fieldRenderNodes($html, $query) as $node) {
        $pairs[] = rawurlencode($node->getAttribute('name')).'='.rawurlencode($node->getAttribute('value'));
    }

    $request = (new PublicSubmissionParser())->parse(submissionFormBody($pairs), 'application/x-www-form-urlencoded');
    $storedDefinition = json_decode($record->definitionJson, false, 64, JSON_THROW_ON_ERROR);
    $values = (new CanonicalSubmittedValues())->validate($storedDefinition, $request, ['answer']);

    expect($values->answer)->toBe($field->default);
})->with(['currency', 'checkbox']);

it('never emits a password value or reads posted answers for prefilling', function(): void {
    $old = $_POST;

    try {
        $_POST = ['values' => ['answer' => 'private-posted-password']];
        $html = fieldRendererTest(['type' => 'password'])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
        $input = fieldRenderElement($html, '//input');

        expect($input->hasAttribute('value'))->toBeFalse();
        expect($input->getAttribute('autocomplete'))->toBe('new-password');
        expect($html)->not->toContain('private-posted-password');
    } finally {
        $_POST = $old;
    }
});

it('does not render hidden or unknown fields', function(): void {
    $renderer = fieldRendererTest(['type' => 'hidden', 'default' => 'server-only']);

    expect(fn() => $renderer->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->toThrow(ContractViolation::class, 'FORM_FIELD_UNAVAILABLE');
    expect(fn() => fieldRendererTest()->render('removed', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->toThrow(ContractViolation::class, 'FORM_FIELD_UNAVAILABLE');
});

it('refuses Draft Disabled or retired records', function(string $state, bool $present): void {
    expect(fn() => new CanonicalFieldRenderer(editorProjectionRecord(state: $state, present: $present), 'en_US'))->toThrow(ContractViolation::class, 'FORM_UNAVAILABLE');
})->with([['draft', true], ['disabled', true], ['disabled', false]]);

it('uses distinct DOM IDs for repeated instances and refuses duplicate IDs', function(): void {
    $renderer = fieldRendererTest(['help' => (object) ['en_US' => 'Help']]);
    $a = $renderer->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    $b = $renderer->render('answer', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
    $ids = [];

    foreach (fieldRenderNodes($a.$b, '//*[@id]') as $node) {
        $ids[] = $node->getAttribute('id');
    }

    expect(count($ids))->toBe(count(array_unique($ids)));
    expect(fn() => $renderer->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))->toThrow(ContractViolation::class, 'FORM_FIELD_DUPLICATE');
    expect(fn() => $renderer->render('answer', 'bad-id'))->toThrow(ContractViolation::class, 'FORM_RENDER_ID_INVALID');
});

it('preserves numeric zero fractional input and exact decimal strings', function(): void {
    $id = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    $zero = fieldRendererTest(['type' => 'number', 'default' => 0])->render('answer', $id);

    expect(fieldRenderElement($zero, '//input')->getAttribute('value'))->toBe('0');
    expect(fieldRenderElement($zero, '//input')->getAttribute('step'))->toBe('any');

    $money = fieldRendererTest(['type' => 'currency', 'default' => '10.00'])->render('answer', $id);

    expect(fieldRenderElement($money, '//input')->getAttribute('value'))->toBe('10.00');
    expect(fieldRenderElement($money, '//input')->getAttribute('inputmode'))->toBe('decimal');
});

it('does not apply UTF-16 browser limits to Unicode code-point constraints', function(): void {
    $html = fieldRendererTest(['default' => '😀', 'validation' => (object) ['max_length' => 1]])->render('answer', 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    $input = fieldRenderElement($html, '//input');

    expect($input->getAttribute('value'))->toBe('😀');
    expect($input->hasAttribute('maxlength'))->toBeFalse();
    expect($input->getAttribute('data-fm-max-length'))->toBe('1');
});