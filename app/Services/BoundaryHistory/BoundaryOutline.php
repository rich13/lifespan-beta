<?php

namespace App\Services\BoundaryHistory;

use InvalidArgumentException;

class BoundaryOutline
{
    private const SOUTH = 49.8;

    private const WEST = -6.5;

    private const NORTH = 55.9;

    private const EAST = 1.9;

    private const EPSILON = 1e-7;

    /**
     * A polygon or multipolygon in EPSG:4326 whose every point lies in England or Wales.
     */
    public static function inEnglandAndWales(array $geojson, string $label): array
    {
        if (($geojson['type'] ?? null) === 'Feature') {
            $geojson = is_array($geojson['geometry'] ?? null) ? $geojson['geometry'] : null;
        }

        if (!is_array($geojson)) {
            throw new InvalidArgumentException($label.' did not include an outline.');
        }

        $type = $geojson['type'] ?? null;
        $coordinates = $geojson['coordinates'] ?? null;
        if (!in_array($type, ['Polygon', 'MultiPolygon'], true) || !is_array($coordinates)) {
            throw new InvalidArgumentException($label.' did not include a polygon outline.');
        }

        $polygons = $type === 'Polygon' ? [$coordinates] : $coordinates;
        $normalised = [];
        foreach ($polygons as $polygon) {
            if (!is_array($polygon) || $polygon === []) {
                throw new InvalidArgumentException($label.' included an empty polygon.');
            }
            $rings = [];
            foreach ($polygon as $ring) {
                if (!is_array($ring)) {
                    throw new InvalidArgumentException($label.' included a ring that is not a list of points.');
                }
                $rings[] = self::closedRing($ring, $label);
            }
            $normalised[] = $rings;
        }

        return [
            'type' => $type,
            'coordinates' => $type === 'Polygon' ? $normalised[0] : $normalised,
        ];
    }

    private static function closedRing(array $ring, string $label): array
    {
        $points = [];
        foreach ($ring as $position) {
            if (!is_array($position) || count($position) < 2 || !is_numeric($position[0]) || !is_numeric($position[1])) {
                throw new InvalidArgumentException($label.' included a point that is not a longitude and latitude.');
            }
            $longitude = (float) $position[0];
            $latitude = (float) $position[1];
            if ($latitude < self::SOUTH || $latitude > self::NORTH || $longitude < self::WEST || $longitude > self::EAST) {
                throw new InvalidArgumentException($label.' falls outside England and Wales.');
            }
            $points[] = [$longitude, $latitude];
        }

        if (count($points) < 4) {
            throw new InvalidArgumentException($label.' included a ring with too few points.');
        }

        $first = $points[0];
        $last = $points[array_key_last($points)];
        $closed = abs($first[0] - $last[0]) < self::EPSILON && abs($first[1] - $last[1]) < self::EPSILON;
        if (!$closed) {
            throw new InvalidArgumentException($label.' included a ring that does not close.');
        }

        $points[array_key_last($points)] = $first;

        return $points;
    }
}
