<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;
use Mithra62\AssetsToFiles\Service\Plan\RunResult;

/**
 * Turns a RunResult into CLI-ready tables and summary lines.
 * Pure formatting — no queries, no state.
 */
class Reporter
{
    /**
     * Issue codes that classify a skipped entry into a summary bucket.
     */
    const MISSING_CODES = [
        Issue::FILE_MISSING_ON_DISK,
        Issue::FILE_UNREADABLE,
        Issue::REGISTER_FAILED,
        Issue::ORPHANED_UPLOAD_DIR,
        Issue::UPLOAD_DIR_PATH_MISSING,
        Issue::MISSING_FOLDER_ROW,
        Issue::REMOTE_SOURCE,
        Issue::SUBFOLDERS_DISABLED,
    ];

    const COLLISION_CODES = [
        Issue::AMBIGUOUS_NATIVE_MATCH,
        Issue::CLEAN_NAME_COLLISION,
    ];

    /**
     * @param FieldPlan[] $plans
     * @return array{headers: string[], rows: array[]}
     */
    public function fieldsTable(array $plans): array
    {
        $rows = [];
        foreach ($plans as $plan) {
            $rows[] = [
                $plan->fieldId,
                $plan->fieldName,
                $plan->siteId,
                $plan->entryCount,
                $plan->selectionCount,
                $plan->multiFileEntryCount,
                $this->statusLabel($plan),
            ];
        }

        return [
            'headers' => ['ID', 'Handle', 'Site', 'Entries', 'Selections', 'Multi-file', 'Status'],
            'rows' => $rows,
        ];
    }

    /**
     * @return string[] Lines describing one field's outcome
     */
    public function fieldDetail(FieldPlan $plan): array
    {
        $lines = [];
        $lines[] = sprintf(
            'Field %d (%s) [site %d]: %s',
            $plan->fieldId,
            $plan->fieldName,
            $plan->siteId,
            $this->statusLabel($plan)
        );

        if ($plan->status === FieldPlan::STATUS_CONVERTED || $plan->status === FieldPlan::STATUS_DRY_RUN) {
            $verb = $plan->status === FieldPlan::STATUS_DRY_RUN ? 'would migrate' : 'migrated';
            $lines[] = sprintf(
                '  %s %d entries; %d skipped; %d native files registered; metadata copied to %d files',
                $verb,
                $plan->status === FieldPlan::STATUS_DRY_RUN ? count($plan->writeSet) : $plan->convertedCount,
                count($plan->skippedEntries),
                $plan->registeredCount,
                $plan->metadataCopiedCount
            );

            $toRegister = 0;
            foreach ($plan->unresolvedPathsByLocation as $paths) {
                $toRegister += count($paths);
            }
            if ($plan->status === FieldPlan::STATUS_DRY_RUN && $toRegister > 0) {
                $lines[] = "  {$toRegister} file(s) have no native record yet and would be registered (thumbnails are generated at that point)";
            }
        }

        foreach ([Issue::SEVERITY_ERROR, Issue::SEVERITY_WARNING, Issue::SEVERITY_INFO] as $severity) {
            foreach ($plan->issuesBySeverity($severity) as $issue) {
                $lines[] = sprintf('  [%s] %s %s', strtoupper($severity), $issue->code, $issue->message);
            }
        }

        return $lines;
    }

    /**
     * @return string[] Summary lines across the whole run
     */
    public function summary(RunResult $result): array
    {
        $converted = 0;
        $entriesWritten = 0;
        $skipped = 0;
        $missing = 0;
        $collisions = 0;
        $unsupported = 0;
        $errors = count($result->errors);
        $warnings = 0;
        $registered = 0;
        $metadata = 0;

        foreach ($result->plans as $plan) {
            $warnings += count($plan->issuesBySeverity(Issue::SEVERITY_WARNING));
            $errors += count($plan->issuesBySeverity(Issue::SEVERITY_ERROR));
            $registered += $plan->registeredCount;
            $metadata += $plan->metadataCopiedCount;

            if ($plan->status === FieldPlan::STATUS_CONVERTED) {
                $converted++;
                $entriesWritten += $plan->convertedCount;
            } elseif ($plan->status === FieldPlan::STATUS_UNSUPPORTED) {
                $unsupported++;
            }

            foreach ($plan->skippedEntries as $code) {
                if (in_array($code, self::MISSING_CODES, true)) {
                    $missing++;
                } elseif (in_array($code, self::COLLISION_CODES, true)) {
                    $collisions++;
                } else {
                    $skipped++;
                }
            }
        }

        $label = $result->dryRun ? 'Would convert' : 'Converted';

        return [
            sprintf('%s:            %d field(s), %d entries', $label, $result->dryRun ? $this->wouldConvert($result) : $converted, $result->dryRun ? $this->wouldWrite($result) : $entriesWritten),
            sprintf('Skipped:              %d entries', $skipped),
            sprintf('Warnings:             %d', $warnings),
            sprintf('Missing Files:        %d entries', $missing),
            sprintf('Collisions:           %d entries', $collisions),
            sprintf('Unsupported Fields:   %d', $unsupported),
            sprintf('Errors:               %d', $errors),
            sprintf('Files Registered:     %d', $registered),
            sprintf('Metadata Copied:      %d files', $metadata),
        ];
    }

    private function wouldConvert(RunResult $result): int
    {
        $count = 0;
        foreach ($result->plans as $plan) {
            if ($plan->status === FieldPlan::STATUS_DRY_RUN) {
                $count++;
            }
        }

        return $count;
    }

    private function wouldWrite(RunResult $result): int
    {
        $count = 0;
        foreach ($result->plans as $plan) {
            if ($plan->status === FieldPlan::STATUS_DRY_RUN) {
                $count += count($plan->writeSet);
            }
        }

        return $count;
    }

    private function statusLabel(FieldPlan $plan): string
    {
        switch ($plan->status) {
            case FieldPlan::STATUS_CONVERTED:
                return 'converted';
            case FieldPlan::STATUS_SKIPPED_ALREADY_FILE:
                return 'already migrated';
            case FieldPlan::STATUS_UNSUPPORTED:
                return 'unsupported';
            case FieldPlan::STATUS_ERROR:
                return 'error';
            case FieldPlan::STATUS_DRY_RUN:
                return 'ready (dry run)';
            default:
                return $plan->status;
        }
    }
}
