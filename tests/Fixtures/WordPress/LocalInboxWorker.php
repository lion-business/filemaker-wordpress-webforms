<?php

declare(strict_types=1);

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Submission\LocalInboxEntry;
use FileMakerForms\Submission\LocalInboxPolicy;
use FileMakerForms\Submission\LocalInboxStore;
use FileMakerForms\Submission\SubmissionContext;
use FileMakerForms\Submission\SubmissionTables;

if (PHP_SAPI !== 'cli') {
    exit;
}

require_once dirname(__DIR__, 2).'/Integration/bootstrap.php';

$line = fgets(STDIN, 2097152);

if (!is_string($line)) {
    exit(2);
}

try {
    $input = json_decode($line, true, 64, JSON_THROW_ON_ERROR);

    if (!is_array($input) || !is_string($input['prefix'] ?? null) || preg_match('/^fmwt_[a-f0-9]{12}_$/D', $input['prefix']) !== 1 || !is_string($input['definition'] ?? null) || !is_string($input['envelope'] ?? null)) {
        throw new RuntimeException('WORKER_INPUT_INVALID');
    }

    $form = new CanonicalFormRecord('f0000000-0000-4000-8000-000000000001', 'f0000000-0000-4000-8000-000000000002', 'contact', 1, $input['definition'], 'active');
    $context = new SubmissionContext(1, $form, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 42, 1, ['email']);
    $entry = LocalInboxEntry::fromSubmission($form, $context, ['email'], $input['envelope'], 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1, new LocalInboxPolicy(90), 1794902400, str_repeat('k', 32));
    $store = new LocalInboxStore(new CatalogueConnection(), new SubmissionTables($input['prefix']));

    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);

    if (trim((string) fgets(STDIN, 16)) !== 'GO') {
        exit(2);
    }

    $created = $store->save($entry);

    fwrite(STDOUT, ($created ? 'CREATED' : 'DUPLICATE')."\n");
} catch (Throwable) {
    fwrite(STDOUT, "FAILED\n");

    exit(1);
}