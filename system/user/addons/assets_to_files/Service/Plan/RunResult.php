<?php

namespace Mithra62\AssetsToFiles\Service\Plan;

/**
 * The outcome of one migration run: every field plan plus run-level errors
 * (unknown --field tokens and the like).
 */
class RunResult
{
    /** @var FieldPlan[] */
    public $plans = [];

    /** @var Issue[] Run-level issues not tied to a single field */
    public $errors = [];

    /** @var bool */
    public $dryRun;

    /**
     * Per-save work the run skipped to get through the batch, each of which
     * needs one equivalent action afterwards. See Reporter::followUps().
     *
     * @var string[] Extension classes suspended during entry writes
     */
    public $suspendedExtensions = [];

    /** @var bool Whether entry revision writing was suppressed */
    public $versioningSuppressed = false;

    public function __construct(bool $dryRun)
    {
        $this->dryRun = $dryRun;
    }

    public function hasFailures(): bool
    {
        if (!empty($this->errors)) {
            return true;
        }

        foreach ($this->plans as $plan) {
            if ($plan->status === FieldPlan::STATUS_ERROR || $plan->status === FieldPlan::STATUS_UNSUPPORTED) {
                return true;
            }
        }

        return false;
    }
}
