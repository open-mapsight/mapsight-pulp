<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use OpenMapsight\Pulp;

/**
 * Sets a property of each feature to the polygons that contain it (SpatialIndex::containing()).
 */
class JoinContainingHandler extends AbstractSpatialJoinHandler
{
    /**
     * @param Pulp|SpatialIndex|array $polygons pipeline, index, FeatureCollection or list of features
     * @param (callable(array $polygon): mixed)|null $mapper default: the polygon's properties;
     *   a null result leaves the polygon out
     * @param (callable(array $geometry): ?array)|null $anchor representative point, see SpatialIndex::containing()
     */
    public function __construct(
        Pulp|SpatialIndex|array $polygons,
        string $property,
        ?callable $mapper = null,
        ?callable $anchor = null,
    ) {
        parent::__construct($polygons, $property, $mapper, $anchor);
    }

    protected function getConstructorParamDefs(): array
    {
        return ['source', 'property', 'mapper', 'anchor'];
    }

    protected function joinFeature(array $feature, SpatialIndex $index): array
    {
        $mapper = $this->cp->mapper ?? static fn(array $polygon): array => is_array($polygon['properties'] ?? null)
            ? $polygon['properties']
            : [];

        $matches = [];
        foreach ($index->containing($feature['geometry'] ?? null, $this->cp->anchor) as $polygon) {
            $value = $mapper($polygon);
            if ($value !== null) {
                $matches[] = $value;
            }
        }

        return self::setProperty($feature, $this->cp->property, $matches);
    }
}
