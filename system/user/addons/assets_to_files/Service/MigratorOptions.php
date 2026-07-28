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

    public function __construct(
        bool $dryRun,
        bool $audit,
        string $multiFilePolicy,
        ?array $fieldFilter,
        int $batchSize = 50
    ) {
        $this->dryRun = $dryRun;
        $this->audit = $audit;
        $this->multiFilePolicy = $multiFilePolicy;
        $this->fieldFilter = $fieldFilter;
        $this->batchSize = max(1, $batchSize);
    }
}
