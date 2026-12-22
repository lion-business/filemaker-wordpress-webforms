<?php

declare(strict_types=1);

namespace FileMakerForms\Editor;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Presentation\VisibleFormProjection;

defined('ABSPATH') || exit;

/** @phpstan-import-type Summary from VisibleFormProjection */
final class EditorFormProjection
{
    /** @return Summary */
    public function summary(CanonicalFormRecord $record, string $locale): array
    {
        return (new VisibleFormProjection())->summary($record, $locale);
    }

    /** @return array{id: string, key: string, revision: int, state: string, name: string, description: string, locale: string, default_locale: string, fields: list<array<string, mixed>>} */
    public function detail(CanonicalFormRecord $record, string $locale): array
    {
        return (new VisibleFormProjection())->detail($record, $locale);
    }
}