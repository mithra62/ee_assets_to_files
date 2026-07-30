<?php

namespace Mithra62\AssetsToFiles\Service;

/**
 * Immutable run configuration parsed from the CLI options.
 */
class MigratorOptions
{
    const MULTI_FILE_STRICT = 'strict';
    const MULTI_FILE_SKIP = 'skip';

    /** @var bool */
    public $dryRun;

    /** @var bool */
    public $audit;

    /** @var string self::MULTI_FILE_* */
    public $multiFilePolicy;

    /** @var array|null Raw --field tokens (ids or short names); null = all Assets fields */
    public $fieldFilter;

    /** @var int ChannelEntry models saved per batch */
    public $batchSize;

    /**
     * Hard cap on entry writes for this run, across all fields; null = no cap.
     *
     * ChannelEntry::save() retains roughly 50 KB per call that gc cannot
     * reclaim, so peak memory grows linearly with entries written and a large
     * field will exhaust memory_limit mid-run. Capping the writes bounds peak
     * memory by run rather than by dataset size: run repeatedly until the
     * report stops saying entries were deferred.
     *
     * @var int|null
     */
    public $maxEntries;

    public function __construct(
        bool $dryRun,
        bool $audit,
        string $multiFilePolicy,
        ?array $fieldFilter,
        ?int $maxEntries = null,
        int $batchSize = 50
    ) {
        $this->dryRun = $dryRun;
        $this->audit = $audit;
        $this->multiFilePolicy = $multiFilePolicy;
        $this->fieldFilter = $fieldFilter;
        $this->maxEntries = ($maxEntries !== null && $maxEntries > 0) ? $maxEntries : null;
        $this->batchSize = max(1, $batchSize);
    }
}
