<?php

namespace Mithra62\AssetsToFiles\Service\Plan;

/**
 * A single finding produced while planning or executing a field migration.
 *
 * Issues are the only channel through which problems travel from the
 * services to the report, so every anomaly gets a machine-readable code,
 * a severity, and enough context to locate the offending record.
 */
class Issue
{
    const SEVERITY_ERROR = 'error';
    const SEVERITY_WARNING = 'warning';
    const SEVERITY_INFO = 'info';

    // Field-level
    const FIELD_ALREADY_FILE = 'FIELD_ALREADY_FILE';
    const FIELD_RESUMED = 'FIELD_RESUMED';
    const ENTRIES_DEFERRED = 'ENTRIES_DEFERRED';
    const FIELD_NOT_ASSETS = 'FIELD_NOT_ASSETS';
    const FIELD_UNKNOWN = 'FIELD_UNKNOWN';
    const GRID_SELECTIONS_PRESENT = 'GRID_SELECTIONS_PRESENT';
    const PRO_VARIABLE_SELECTIONS = 'PRO_VARIABLE_SELECTIONS';
    const DRAFT_SELECTIONS = 'DRAFT_SELECTIONS';
    const SETTINGS_WIDENED = 'SETTINGS_WIDENED';
    const SETTINGS_UNREADABLE = 'SETTINGS_UNREADABLE';

    // Selection / entry-level
    const MULTI_FILE_ENTRY = 'MULTI_FILE_ENTRY';
    const MULTI_FILE_ENTRY_SKIPPED = 'MULTI_FILE_ENTRY_SKIPPED';
    const ORPHANED_SELECTION = 'ORPHANED_SELECTION';
    const DUPLICATE_SELECTION = 'DUPLICATE_SELECTION';
    const REMOTE_SOURCE = 'REMOTE_SOURCE';
    const MISSING_FOLDER_ROW = 'MISSING_FOLDER_ROW';
    const ALREADY_MIGRATED = 'ALREADY_MIGRATED';
    const DATA_COLUMN_MISMATCH = 'DATA_COLUMN_MISMATCH';
    const DATA_WITHOUT_SELECTION = 'DATA_WITHOUT_SELECTION';
    const FIELD_NOT_ON_CHANNEL = 'FIELD_NOT_ON_CHANNEL';

    // Upload directory
    const ORPHANED_UPLOAD_DIR = 'ORPHANED_UPLOAD_DIR';
    const UPLOAD_DIR_PATH_MISSING = 'UPLOAD_DIR_PATH_MISSING';
    const SUBFOLDERS_DISABLED = 'SUBFOLDERS_DISABLED';

    // Native file resolution / registration
    const AMBIGUOUS_NATIVE_MATCH = 'AMBIGUOUS_NATIVE_MATCH';
    const FILE_MISSING_ON_DISK = 'FILE_MISSING_ON_DISK';
    const FILE_UNREADABLE = 'FILE_UNREADABLE';
    const DISK_CHECK_FAILED = 'DISK_CHECK_FAILED';
    const NEEDS_CLEANING = 'NEEDS_CLEANING';
    const FILE_RENAMED_ON_SYNC = 'FILE_RENAMED_ON_SYNC';
    const REGISTER_FAILED = 'REGISTER_FAILED';
    const DIRECTORY_REGISTER_FAILED = 'DIRECTORY_REGISTER_FAILED';

    // Collisions
    const DUPLICATE_ASSET_IDENTITY = 'DUPLICATE_ASSET_IDENTITY';
    const CASE_ONLY_COLLISION = 'CASE_ONLY_COLLISION';
    const CLEAN_NAME_COLLISION = 'CLEAN_NAME_COLLISION';

    // Execution
    const FIELDTYPE_STILL_ASSETS = 'FIELDTYPE_STILL_ASSETS';
    const ENTRY_WRITE_FAILED = 'ENTRY_WRITE_FAILED';
    const METADATA_COPY_FAILED = 'METADATA_COPY_FAILED';

    /** @var string */
    public $code;

    /** @var string */
    public $severity;

    /** @var string */
    public $message;

    /** @var array */
    public $context;

    public function __construct(string $code, string $severity, string $message, array $context = [])
    {
        $this->code = $code;
        $this->severity = $severity;
        $this->message = $message;
        $this->context = $context;
    }

    public static function error(string $code, string $message, array $context = []): Issue
    {
        return new self($code, self::SEVERITY_ERROR, $message, $context);
    }

    public static function warning(string $code, string $message, array $context = []): Issue
    {
        return new self($code, self::SEVERITY_WARNING, $message, $context);
    }

    public static function info(string $code, string $message, array $context = []): Issue
    {
        return new self($code, self::SEVERITY_INFO, $message, $context);
    }
}
