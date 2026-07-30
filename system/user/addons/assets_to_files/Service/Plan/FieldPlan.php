<?php

namespace Mithra62\AssetsToFiles\Service\Plan;

/**
 * Everything known about one channel field being migrated: its definition,
 * translated settings, per-entry resolutions, and every issue found along
 * the way. Built during planning, consumed during execution and reporting.
 */
class FieldPlan
{
    const STATUS_PENDING = 'pending';
    const STATUS_CONVERTED = 'converted';
    const STATUS_PARTIAL = 'partial';
    const STATUS_SKIPPED_ALREADY_FILE = 'skipped_already_file';
    const STATUS_UNSUPPORTED = 'unsupported';
    const STATUS_ERROR = 'error';
    const STATUS_DRY_RUN = 'dry_run';

    /** @var int */
    public $fieldId;

    /** @var int */
    public $siteId;

    /** @var string */
    public $fieldName;

    /** @var string */
    public $fieldLabel;

    /** @var string */
    public $fieldType;

    /** @var bool Data lives in shared exp_channel_data instead of exp_channel_data_field_X */
    public $legacyFieldData;

    /** @var array Decoded Assets settings */
    public $assetsSettings = [];

    /** @var array Translated native File settings */
    public $translatedSettings = [];

    /** @var string */
    public $status = self::STATUS_PENDING;

    /**
     * Already 'file' in the database when this run started, but still holding
     * unmigrated entries — an earlier run flipped the definition and then
     * stopped (crash, or a --max-entries budget) partway through its writes.
     * The definition and its settings must be left alone; only the remaining
     * entry values are written.
     *
     * @var bool
     */
    public $resuming = false;

    /** @var int Entries left unwritten because the --max-entries budget ran out */
    public $deferredCount = 0;

    /** @var array<int, SelectionResolution[]> entry_id => resolutions (post-dedupe) */
    public $entries = [];

    /** @var array<int, int> Final write set: entry_id => native file_id */
    public $writeSet = [];

    /** @var array<int, string> Entries excluded from the write set: entry_id => issue code */
    public $skippedEntries = [];

    /** @var array<int, string[]> Paths with no native record yet: upload_location_id => paths */
    public $unresolvedPathsByLocation = [];

    /** @var Issue[] */
    public $issues = [];

    /** @var int Standalone selection count (informational, from discovery) */
    public $selectionCount = 0;

    /** @var int Distinct entries with standalone selections */
    public $entryCount = 0;

    /** @var int Entries holding more than one selected asset */
    public $multiFileEntryCount = 0;

    /** @var int Entries written during execution */
    public $convertedCount = 0;

    /** @var int Native file records created by the registrar */
    public $registeredCount = 0;

    /** @var int Native file records that received Assets metadata */
    public $metadataCopiedCount = 0;

    public function __construct(
        int $fieldId,
        int $siteId,
        string $fieldName,
        string $fieldLabel,
        string $fieldType,
        bool $legacyFieldData
    ) {
        $this->fieldId = $fieldId;
        $this->siteId = $siteId;
        $this->fieldName = $fieldName;
        $this->fieldLabel = $fieldLabel;
        $this->fieldType = $fieldType;
        $this->legacyFieldData = $legacyFieldData;
    }

    public function addIssue(Issue $issue): void
    {
        $this->issues[] = $issue;
    }

    /**
     * @return Issue[]
     */
    public function issuesBySeverity(string $severity): array
    {
        return array_values(array_filter($this->issues, function (Issue $issue) use ($severity) {
            return $issue->severity === $severity;
        }));
    }

    public function hasBlockingErrors(): bool
    {
        return $this->status === self::STATUS_ERROR || $this->status === self::STATUS_UNSUPPORTED;
    }
}
