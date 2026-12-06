<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson;

use InvalidArgumentException;
use OpenMapsight\Pulp;

/**
 * Sets a property of each feature to the features within a distance of it, nearest first
 * (SpatialIndex::within()).
 */
class JoinWithinHandler extends AbstractSpatialJoinHandler
{
    /**
     * @param Pulp|SpatialIndex|array $features pipeline, index, FeatureCollection or list of features
     * @param float $meters geodesic distance in metres
     * @param (callable(array $feature, float $distance): mixed)|null $mapper default: the
     *   feature's properties plus `distance` in whole metres; a null result leaves the feature out
     * @param int|null $limit keep at most this many nearest features
     */
    public function __construct(
        Pulp|SpatialIndex|array $features,
        float $meters,
        string $property,
        ?callable $mapper = null,
        ?int $limit = null,
    ) {
        if (is_nan($meters) || $meters < 0.0) {
            throw new InvalidArgumentException('Distance must be a number of metres >= 0, got ' . $meters);
        }

        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('Limit must be at least 1, got ' . $limit);
        }

        parent::__construct($features, $meters, $property, $mapper, $limit);
    }

    protected function getConstructorParamDefs(): array
    {
        return ['source', 'meters', 'property', 'mapper', 'limit'];
    }

    protected function joinFeature(array $feature, SpatialIndex $index): array
    {
        $mapper = $this->cp->mapper ?? static fn(array $match, float $distance): array => [
            ...(is_array($match['properties'] ?? null) ? $match['properties'] : []),
            'distance' => (int) round($distance),
        ];

        $matches = [];
        foreach ($index->within($feature['geometry'] ?? null, $this->cp->meters, $this->cp->limit) as $hit) {
            $value = $mapper($hit['feature'], $hit['distance']);
            if ($value !== null) {
                $matches[] = $value;
            }
        }

        return self::setProperty($feature, $this->cp->property, $matches);
    }
}
