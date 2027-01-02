<?php

declare(strict_types=1);

namespace OpenMapsight\pulpjobs;

use OpenMapsight\Pulp;

/**
 * A job that builds one or more Pulp pipelines and runs them in order.
 *
 * Each pipeline's result files are counted as `files` in the run history.
 */
abstract class PipelineJob implements Job
{
    /**
     * @return Pulp|iterable<Pulp>
     */
    abstract protected function pipeline(JobContext $context): Pulp|iterable;

    public function run(JobContext $context): void
    {
        $pipelines = $this->pipeline($context);

        foreach ($pipelines instanceof Pulp ? [$pipelines] : $pipelines as $pipeline) {
            $context->count('files', count($pipeline->run()));
        }
    }
}
