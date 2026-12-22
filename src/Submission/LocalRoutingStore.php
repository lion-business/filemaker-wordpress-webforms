<?php

declare(strict_types=1);

namespace FileMakerForms\Submission;

use Closure;
use FileMakerForms\Catalogue\CanonicalFormRecord;
use FileMakerForms\Catalogue\CatalogueConnection;
use FileMakerForms\Contracts\ContractViolation;
use InvalidArgumentException;
use RuntimeException;

defined('ABSPATH') || exit;

final class LocalRoutingStore
{
    /** @var Closure(): string */
    private Closure $newId;

    /** @param (Closure(): string)|null $newId */
    public function __construct(private CatalogueConnection $db, private SubmissionTables $tables, ?Closure $newId = null) 
    {
        $this->newId = $newId ?? static fn(): string => wp_generate_uuid4();
    }

    /**
     * @return array{
     *     revision: int,
     *     enabled: bool,
     *     destination_id: ?string
     * }
     */
    public function snapshot(int $siteId): array
    {
        $this->site($siteId);

        LocalRoutingSchema::verify($this->db, $this->tables);

        $table = LocalRoutingSchema::table($this->tables);
        $rows = $this->db->rows($this->db->sql("SELECT destination_id,revision,enabled FROM `{$table}` WHERE site_id=%d", $siteId));

        if ($rows === []) {
            return ['revision' => 0, 'enabled' => false, 'destination_id' => null];
        }

        $row = $rows[0];
        $id = (string) $row['destination_id'];
        $revision = (int) $row['revision'];

        if (!CanonicalFormRecord::isUuid($id) || $revision < 1 || $revision > 9007199254740991 || !in_array((string) $row['enabled'], ['0', '1'], true)) {
            throw new RuntimeException('LOCAL_ROUTE_INVALID');
        }

        return ['revision' => $revision, 'enabled' => (string) $row['enabled'] === '1', 'destination_id' => $id];
    }

    public function current(int $siteId): ?LocalSubmissionRoute
    {
        $saved = $this->snapshot($siteId);

        if (!$saved['enabled'] || $saved['destination_id'] === null) {
            return null;
        }

        $days = (new LocalInboxSettings())->days();

        if ($days === null) {
            return null;
        }

        return new LocalSubmissionRoute($siteId, $saved['destination_id'], $saved['revision'], new LocalInboxPolicy($days));
    }

    public function save(int $siteId, bool $enabled, int $expectedRevision): void 
    {
        $this->site($siteId);

        if ($expectedRevision < 0 || $expectedRevision > 9007199254740991) {
            throw new InvalidArgumentException('LOCAL_ROUTE_REVISION_INVALID');
        }

        if ($enabled) {
            new LocalInboxPolicy((new LocalInboxSettings())->days());

            LocalInboxSchema::verify($this->db, $this->tables);
            SubmissionSchema::verify($this->db, $this->tables);
        }

        LocalRoutingSchema::verify($this->db, $this->tables);

        $table = LocalRoutingSchema::table($this->tables);

        $this->db->atomic(function() use($siteId, $enabled, $expectedRevision, $table): void {
            $rows = $this->db->rows($this->db->sql("SELECT revision,enabled FROM `{$table}` WHERE site_id=%d FOR UPDATE", $siteId));

            if ($rows === []) {
                if ($expectedRevision !== 0) {
                    throw new ContractViolation('LOCAL_ROUTE_CHANGED');
                }

                $id = ($this->newId)();

                if (!CanonicalFormRecord::isUuid($id)) {
                    throw new RuntimeException('LOCAL_ROUTE_ID_INVALID');
                }

                $this->db->run($this->db->sql("INSERT INTO `{$table}` (site_id,destination_id,revision,enabled) VALUES (%d,%s,1,%d)", $siteId, $id, (int) $enabled));

                return;
            }

            $revision = (int) $rows[0]['revision'];

            if ($revision !== $expectedRevision) {
                throw new ContractViolation('LOCAL_ROUTE_CHANGED');
            }

            if ((int) $rows[0]['enabled'] === (int) $enabled) {
                return;
            }

            if ($revision >= 9007199254740991) {
                throw new ContractViolation('LOCAL_ROUTE_CHANGED');
            }

            $changed = $this->db->run($this->db->sql("UPDATE `{$table}` SET enabled=%d,revision=%d WHERE site_id=%d AND revision=%d", (int) $enabled, $revision + 1, $siteId, $revision));

            if ($changed !== 1) {
                throw new RuntimeException('LOCAL_ROUTE_SAVE_UNCONFIRMED');
            }
        });
    }

    private function site(int $siteId): void
    {
        if ($siteId < 1) {
            throw new InvalidArgumentException('LOCAL_ROUTE_SITE_INVALID');
        }
    }
}