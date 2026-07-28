<?php

namespace Mithra62\AssetsToFiles\Service;

use Mithra62\AssetsToFiles\Service\Plan\FieldPlan;
use Mithra62\AssetsToFiles\Service\Plan\Issue;

/**
 * Translates Assets field settings into a clean native File configuration.
 *
 * Only meaningful settings survive: the allowed upload directory. Assets UI
 * preferences (view, thumb_size, show_cols, ...) are discarded, and native
 * defaults fill the rest. The `multi` setting is intentionally ignored —
 * whether an entry actually holds multiple files is decided from the data.
 */
class FieldSettingsTranslator
{
    /**
     * @return array The native File field settings to store
     */
    public function translate(FieldPlan $plan, UploadDirectoryResolver $directories): array
    {
        $native = [
            'field_content_type' => 'all',
            'allowed_directories' => 'all',
            'show_existing' => 'y',
            'num_existing' => 50,
            'field_fmt' => 'none',
        ];

        $filedirs = $plan->assetsSettings['filedirs'] ?? 'all';

        if ($filedirs === 'all' || $filedirs === '' || $filedirs === null) {
            return $native;
        }

        if (!is_array($filedirs)) {
            $filedirs = [$filedirs];
        }

        $localDirIds = [];
        $hasRemote = false;

        foreach ($filedirs as $filedir) {
            $filedir = trim((string) $filedir);
            if ($filedir === '') {
                continue;
            }

            // Assets stores either 'ee:N' or (in older versions) a bare 'N'.
            if (preg_match('/^ee:(\d+)$/', $filedir, $m)) {
                $localDirIds[] = (int) $m[1];
            } elseif (ctype_digit($filedir)) {
                $localDirIds[] = (int) $filedir;
            } else {
                $hasRemote = true;
            }
        }

        $localDirIds = array_values(array_unique($localDirIds));

        if (count($localDirIds) === 1 && !$hasRemote && $directories->resolve($localDirIds[0]) !== null) {
            $native['allowed_directories'] = (string) $localDirIds[0];

            return $native;
        }

        // Native File fields allow exactly one directory or all of them, so
        // multi-directory / remote / missing-directory configs widen to 'all'.
        $reason = $hasRemote
            ? 'remote sources are configured'
            : (count($localDirIds) > 1 ? 'multiple upload directories are configured' : 'the configured upload directory no longer exists');

        $plan->addIssue(Issue::warning(
            Issue::SETTINGS_WIDENED,
            "Field {$plan->fieldId} ({$plan->fieldName}): {$reason}; 'Allowed directory' widened to All.",
            ['field_id' => $plan->fieldId, 'filedirs' => $filedirs]
        ));

        return $native;
    }
}
