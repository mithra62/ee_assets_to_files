<?php

namespace Mithra62\AssetsToFiles\Commands;

use ExpressionEngine\Cli\Cli;
use Mithra62\AssetsToFiles\Service\AssetsResolver;
use Mithra62\AssetsToFiles\Service\CollisionDetector;
use Mithra62\AssetsToFiles\Service\EntryVersioningSuppressor;
use Mithra62\AssetsToFiles\Service\ExtensionSuspender;
use Mithra62\AssetsToFiles\Service\FieldDiscoveryService;
use Mithra62\AssetsToFiles\Service\FieldSettingsTranslator;
use Mithra62\AssetsToFiles\Service\FilesystemAuditor;
use Mithra62\AssetsToFiles\Service\Migrator;
use Mithra62\AssetsToFiles\Service\MigratorOptions;
use Mithra62\AssetsToFiles\Service\NativeFileRegistrar;
use Mithra62\AssetsToFiles\Service\NativeFileResolver;
use Mithra62\AssetsToFiles\Service\Reporter;
use Mithra62\AssetsToFiles\Service\UploadDirectoryResolver;

/**
 * The add-on's single public interface: a CLI command that migrates
 * EEHarbor Assets fields to native ExpressionEngine File fields in place.
 */
class CommandMigrate extends Cli
{
    /** @var string */
    public $name = 'Assets to Files Migrator';

    /** @var string */
    public $signature = 'assets-to-files:migrate';

    /** @var string */
    public $description = 'Migrates EEHarbor Assets fields to native File fields, preserving field IDs, handles, and labels';

    /** @var string */
    public $summary = 'Converts Assets fields in place to native File fields: entry values become {file:ID:url} references, native file records are created where missing, and Assets data is left untouched for rollback.';

    /** @var string */
    public $usage = 'php eecli.php assets-to-files:migrate --dry-run --audit' . PHP_EOL
        . '       php eecli.php assets-to-files:migrate --field=12,18,27' . PHP_EOL
        . '       php eecli.php assets-to-files:migrate --multi-file=skip --yes';

    /** @var array */
    public $commandOptions = [
        'field,f:' => 'Comma-separated Assets field IDs or short names to migrate (default: every Assets field)',
        'dry-run,d' => 'Validate and report only; nothing is written',
        'audit' => 'Filesystem-heavy checks: file existence, readability, rename predictions, collisions',
        'multi-file:' => 'Entries holding multiple assets: "strict" marks the field unsupported (default), "skip" migrates the field and leaves those entries for manual cleanup',
        'max-entries:' => 'Stop after writing this many entries (all fields combined) and report what remains. Use on low memory_limit hosts: peak memory grows with entries written, so re-run until nothing is deferred',
        'yes,y' => 'Skip the database-backup confirmation prompt',
    ];

    public function handle()
    {
        ee()->lang->loadfile('filemanager');
        ee()->load->library('session');

        $this->guardEnvironment();

        $options = $this->buildOptions();

        if (!$options->dryRun && !$this->option('--yes', false)) {
            $confirmed = $this->confirm('This will modify field definitions and entry data. Have you created a database backup?');
            if (!$confirmed) {
                $this->fail('Aborted. Create a database backup (php eecli.php backup:database) and run again.');
            }
        }

        $reporter = new Reporter();
        $migrator = $this->buildMigrator($options);

        $result = $migrator->run();

        foreach ($result->errors as $issue) {
            $this->error($issue->message);
        }

        $table = $reporter->fieldsTable($result->plans);
        if (!empty($table['rows'])) {
            $this->info($options->dryRun ? 'Assets Fields Found (dry run)' : 'Assets Fields Found');
            $this->table($table['headers'], $table['rows']);
        } else {
            $this->info('No Assets fields found.');
        }

        foreach ($result->plans as $plan) {
            foreach ($reporter->fieldDetail($plan) as $line) {
                $this->write($line);
            }
        }

        $this->write('');
        $this->info('Summary');
        foreach ($reporter->summary($result) as $line) {
            $this->write($line);
        }

        $followUps = $reporter->followUps($result);
        if (!empty($followUps)) {
            $this->write('');
            $this->info('Follow-up');
            foreach ($followUps as $line) {
                $this->write($line);
            }
        }

        if ($result->hasFailures()) {
            $this->fail('Completed with errors; see the report above.');
        }

        $bytes = memory_get_usage();
        if ($bytes >= 1048576) {
            $bytes = number_format($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) {
            $bytes =  number_format($bytes / 1024, 2) . ' KB';
        }

        $this->info($options->dryRun ? 'Dry run complete. No changes were made. Memory usage: ' . $bytes : 'Migration complete. Memory usage: ' . $bytes);
    }

    private function guardEnvironment(): void
    {
        if (bool_config_item('file_manager_compatibility_mode')) {
            $this->fail(
                'file_manager_compatibility_mode is enabled. This migration writes the modern {file:ID:url} format '
                . 'and requires the current file manager; disable compatibility mode first.'
            );
        }

        if (defined('APP_VER') && version_compare(APP_VER, '7.4.0', '<')) {
            $this->fail('ExpressionEngine 7.4.0 or later is required (found ' . APP_VER . ').');
        }

        if (!ee()->db->table_exists('assets_selections') || !ee()->db->table_exists('assets_files')) {
            $this->fail('The Assets tables (exp_assets_selections / exp_assets_files) were not found. Is Assets installed?');
        }

        $assetsVersion = ee()->db->select('module_version')
            ->where('module_name', 'Assets')
            ->get('modules')
            ->row('module_version');

        if ($assetsVersion && version_compare($assetsVersion, '5.0.7', '<')) {
            $this->fail(
                "Assets {$assetsVersion} is older than 5.0.7; its schema predates what this migration reads. "
                . 'Update Assets first.'
            );
        }
    }

    private function buildOptions(): MigratorOptions
    {
        $fieldFilter = null;
        $fieldOption = $this->option('--field');
        if ($fieldOption !== null && $fieldOption !== '') {
            $fieldFilter = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $fieldOption)))));
            if (empty($fieldFilter)) {
                $this->fail('--field was given but contains no usable field IDs or names.');
            }
        }

        $multiFile = strtolower((string) $this->option('--multi-file', MigratorOptions::MULTI_FILE_STRICT));
        if (!in_array($multiFile, [MigratorOptions::MULTI_FILE_STRICT, MigratorOptions::MULTI_FILE_SKIP], true)) {
            $this->fail("--multi-file must be 'strict' or 'skip' (got '{$multiFile}').");
        }

        $maxEntries = null;
        $maxOption = $this->option('--max-entries');
        if ($maxOption !== null && $maxOption !== '') {
            if (!ctype_digit((string) $maxOption) || (int) $maxOption < 1) {
                $this->fail("--max-entries must be a positive integer (got '{$maxOption}').");
            }
            $maxEntries = (int) $maxOption;
        }

        return new MigratorOptions(
            (bool) $this->option('--dry-run', false),
            (bool) $this->option('--audit', false),
            $multiFile,
            $fieldFilter,
            $maxEntries
        );
    }

    private function buildMigrator(MigratorOptions $options): Migrator
    {
        $nativeFiles = new NativeFileResolver();

        return new Migrator(
            new FieldDiscoveryService(),
            new AssetsResolver(),
            new UploadDirectoryResolver(),
            $nativeFiles,
            new NativeFileRegistrar($nativeFiles),
            new FieldSettingsTranslator(),
            new CollisionDetector(),
            new FilesystemAuditor(),
            new ExtensionSuspender(),
            new EntryVersioningSuppressor(),
            $options,
            function (string $message, bool $newline = true) {
                if ($newline) {
                    $this->write($message);
                } else {
                    echo $message;
                }
            }
        );
    }
}
