<?php
declare(strict_types=1);

/*
* CLI-only and accepts only an isolated fmwt_ table prefix
*/

if (PHP_SAPI !== 'cli') {
    exit;
}

require dirname(__DIR__, 2).'/Integration/bootstrap.php';

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Submission\SubmissionAdmissionStore;
use FileMakerForms\Submission\SubmissionAttempt;
use FileMakerForms\Submission\SubmissionContext;
use FileMakerForms\Submission\SubmissionRatePolicy;
use FileMakerForms\Submission\SubmissionTables;

try {
    $input = json_decode((string) fgets(STDIN, 16384), true, 32, JSON_THROW_ON_ERROR);

    if (!is_array($input) || !is_string($input['prefix'] ?? null) || !str_starts_with($input['prefix'], 'fmwt_')) {
        throw new RuntimeException('INVALID_TEST_SCOPE');
    }

    $form = new CanonicalFormRecord('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'submission', 1, $input['definition'], 'active');
    $context = new SubmissionContext(1, $form, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 42, 1, ['email']);
    $attempt = new SubmissionAttempt($context, $input['request'], str_repeat('s', 64), (object) ['email' => 'private@example.com'], 'dddddddd-dddd-4ddd-8ddd-dddddddddddd', 1, str_repeat('k', 32));
    $store = new SubmissionAdmissionStore(new CatalogueConnection(), new SubmissionTables($input['prefix']), new SubmissionRatePolicy(str_repeat('k', 32), $input['peer_limit']));

    echo "READY\n";
    fflush(STDOUT);

    if (trim((string) fgets(STDIN)) !== 'GO') {
        throw new RuntimeException('MISSING_BARRIER');
    }

    echo "ATTEMPTING\n";
    fflush(STDOUT);

    try {
        if (($input['action'] ?? 'admit') === 'claim') {
            $output = ['result' => $store->claim(1, $input['request'], $input['owner'], 1001) ? 'claimed' : 'not_claimed'];
        } else {
            $result = $store->admit($attempt, '192.0.2.1', 1000);
            $output = ['result' => $result->created ? 'new' : 'duplicate'];
        }
    } catch (ContractViolation $e) {
        $output = ['result' => $e->reason];
    }

    echo json_encode($output, JSON_THROW_ON_ERROR)."\n";
} catch (Throwable) {
    echo "WORKER_FAILED\n";
    exit(1);
}