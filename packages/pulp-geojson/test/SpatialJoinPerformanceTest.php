<?php

declare(strict_types=1);

namespace OpenMapsight\pulpgeojson\dev\test;

use OpenMapsight\Pulp;
use OpenMapsight\PulpGeoJSON;
use OpenMapsight\pulpgeojson\dev\test\SpatialFixtures as F;
use OpenMapsight\pulpgeojson\SpatialIndex;
use PHPUnit\Framework\TestCase;

/**
 * Rough guard against losing the bounding-box prefilter: 200 lines and polygons joined
 * against 2,000 points within 150 m, in a 14 km × 13 km area.
 *
 * Measured on PHP 8.5 (one laptop core): indexing 2,000 points about 5 ms, the join about
 * 35 ms. Comparing every pair without the prefilter takes tens of seconds.
 */
class SpatialJoinPerformanceTest extends TestCase
{
    private int $seed = 20261206;

    public function testJoinWithinIsFastAndSymmetric(): void
    {
        $points = [];
        for ($i = 0; $i < 2000; $i++) {
            $points[] = F::feature(F::point($this->random(10.0, 10.2), $this->random(50.0, 50.12)), ['id' => $i]);
        }

        $subjects = [];
        for ($i = 0; $i < 150; $i++) {
            $lng = $this->random(10.0, 10.2);
            $lat = $this->random(50.0, 50.12);
            $positions = [[$lng, $lat]];
            for ($j = 0; $j < 19; $j++) {
                $lng += $this->random(-0.001, 0.001);
                $lat += $this->random(-0.0007, 0.0007);
                $positions[] = [$lng, $lat];
            }
            $subjects[] = F::feature(F::line(...$positions), ['id' => 'line ' . $i]);
        }
        for ($i = 0; $i < 50; $i++) {
            $west = $this->random(10.0, 10.195);
            $south = $this->random(50.0, 50.115);
            $ring = F::rectangle($west, $south, $west + $this->random(0.002, 0.006), $south + $this->random(0.001, 0.004));
            $subjects[] = F::feature(['type' => 'Polygon', 'coordinates' => [$ring]], ['id' => 'area ' . $i]);
        }

        $start = hrtime(true);
        $result = Pulp::start()
            ->pipe(Pulp::src(F::file('subjects.geojson', F::collection($subjects))))
            ->pipe(PulpGeoJSON::joinWithin(F::collection($points), 150.0, 'points'))
            ->run();
        $seconds = (hrtime(true) - $start) / 1e9;

        $matches = array_sum(array_map(
            static fn(array $feature): int => count($feature['properties']['points']),
            $result[0]->content['features'],
        ));

        $reverse = SpatialIndex::fromFeatures($subjects);
        $reverseMatches = 0;
        foreach ($points as $point) {
            $reverseMatches += count($reverse->within($point['geometry'], 150.0));
        }

        $this->assertGreaterThan(100, $matches);
        $this->assertSame($reverseMatches, $matches);
        $this->assertLessThan(10.0, $seconds, 'the bounding-box prefilter keeps the join local');
    }

    private function random(float $min, float $max): float
    {
        $this->seed = ($this->seed * 1103515245 + 12345) % 2147483648;

        return $min + ($max - $min) * $this->seed / 2147483648;
    }
}
