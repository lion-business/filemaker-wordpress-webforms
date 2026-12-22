<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\WordPressCatalogueStore;
use FileMakerForms\Contracts\ContractViolation;
use FileMakerForms\Editor\WordPressEditorCatalogue;
use FileMakerForms\Presentation\VisibleFormProjection;
use InvalidArgumentException;

defined('ABSPATH') || exit;

/**
 * @phpstan-type Row array{
 *     id: string,
 *     name: string,
 *     state: string,
 *     generation: int,
 *     digest: string,
 *     script: bool,
 *     assistant: bool,
 *     destination_status: string
 * }
 */
final class LocalFormsWorkflow
{
    public function __construct(private WordPressCatalogueStore $catalogue, private WordPressEditorCatalogue $forms, private LocalRoutingStore $routes, private int $siteId, private ?FileMakerDeliveryService $fileMaker = null)
    {
        if ($siteId < 1) {
            throw new InvalidArgumentException('LOCAL_ROUTE_SITE_INVALID');
        }
    }

    /**
     * @return array{
     *     revision: int,
     *     enabled: bool,
     *     destination_id: ?string
     * }
     */
    public function route(): array
    {
        return $this->routes->snapshot($this->siteId);
    }

    public function configure(bool $enabled, int $expectedRevision): void 
    {
        $this->routes->save($this->siteId, $enabled, $expectedRevision);
    }

    /** @return array{rows: list<Row>, next: string|null} */
    public function page(?string $after = null): array
    {
        $page = $this->forms->page($after);
        $rows = [];

        foreach ($page['records'] as $form) {
            $summary = (new VisibleFormProjection())->summary($form, get_locale());
            $source = $this->catalogue->source($form->sourceId);
            $destinationStatus = '';

            if ($this->fileMaker !== null) {
                $candidate = clone $form;
                $candidate->state = 'active';

                try {
                    $target = $this->fileMaker->target($this->siteId, $candidate)['target'];
                    $destinationStatus = $target->database.' / '.($target->mode === 'odata_script' ? $target->script : $target->layout);

                } catch (ContractViolation $error) {
                    $destinationStatus = $error->reason === 'TARGET_NEEDS_REMAPPING' ? __('Needs remapping', 'filemaker-forms') : __('Submission destination unavailable', 'filemaker-forms');
                }
            }

            $rows[] = [
                'id' => $form->id,
                'name' => $summary['name'],
                'state' => $form->state,
                'generation' => (int) $source['generation'],
                'digest' => hash('sha256', $form->definitionJson),
                'script' => $source['method'] === 'script',
                'assistant' => $source['method'] === 'assistant',
                'destination_status' => $destinationStatus,
            ];
        }

        return ['rows' => $rows, 'next' => $page['next']];
    }

    public function setState(string $id, string $state, int $expectedGeneration, string $expectedDigest): void 
    {
        if (!CanonicalFormRecord::isUuid($id) || !in_array($state, ['active', 'disabled'], true) || $expectedGeneration < 0 || $expectedGeneration >= 9007199254740991 || preg_match('/^[a-f0-9]{64}$/D', $expectedDigest) !== 1) {
            throw new InvalidArgumentException('FORM_STATE_REQUEST_INVALID');
        }

        $before = $this->forms->find($id);

        if ($before === null) {
            throw new ContractViolation('FORM_UNAVAILABLE');
        }

        $this->catalogue->transaction(function() use($before, $state, $expectedGeneration, $expectedDigest): void {
            $generation = $this->catalogue->lockSource($before->sourceId);

            if ($generation !== $expectedGeneration) {
                throw new ContractViolation('SOURCE_CHANGED');
            }

            $records = $this->catalogue->formsForImport($before->sourceId, [$before->key]);
            $current = $records[$before->key] ?? null;

            if ($current === null || !$current->present || $current->id !== $before->id || !hash_equals($expectedDigest, hash('sha256', $current->definitionJson))) {
                throw new ContractViolation('FORM_CHANGED');
            }

            $candidate = clone $current;
            $candidate->state = $state;

            if ($state === 'active') {
                if ($this->fileMaker !== null) {
                    $this->fileMaker->target($this->siteId, $candidate);

                } elseif ($this->routes->current($this->siteId) === null) {
                    throw new ContractViolation('LOCAL_ROUTE_REQUIRED');
                    
                }

                (new LocalInboxEligibility())->validate($candidate);
            }

            if ($current->state === $state) {
                return;
            }

            $this->catalogue->save($candidate);
            $this->catalogue->setGeneration($before->sourceId, $generation + 1);
        });
    }
}