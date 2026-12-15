<?php

namespace App\Services\BoundaryHistory;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class OnsCountyBoundaryClient
{
    private const ENDPOINT = 'https://services1.arcgis.com/ESMARspQHYMw9BZ9/arcgis/rest/services';

    /**
     * One county polygon from an Office for National Statistics layer, reprojected to EPSG:4326.
     */
    public function county(string $service, string $nameField, string $countyName): array
    {
        $this->assertQuery($service, $nameField, $countyName);

        $response = Http::timeout(120)
            ->withHeaders(['User-Agent' => config('app.user_agent')])
            ->acceptJson()
            ->get(self::ENDPOINT.'/'.$service.'/FeatureServer/0/query', [
                'where' => "UPPER({$nameField})='".strtoupper($countyName)."'",
                'outFields' => $nameField,
                'returnGeometry' => 'true',
                'outSR' => '4326',
                'f' => 'geojson',
            ]);

        if (!$response->successful()) {
            throw new RuntimeException("Office for National Statistics could not be reached for {$service}.");
        }

        $payload = $response->json();
        if (!is_array($payload)) {
            throw new RuntimeException("Office for National Statistics returned nothing readable for {$service}.");
        }
        if (isset($payload['error'])) {
            $message = is_array($payload['error']) ? ($payload['error']['message'] ?? 'unknown error') : (string) $payload['error'];
            throw new RuntimeException("Office for National Statistics rejected the query for {$service}: {$message}");
        }

        $crsName = $payload['crs']['properties']['name'] ?? null;
        if ($crsName !== null && !str_contains((string) $crsName, '4326')) {
            throw new RuntimeException("Office for National Statistics returned {$crsName} for {$service}. EPSG:4326 is required.");
        }

        $features = $payload['features'] ?? null;
        if (!is_array($features)) {
            throw new RuntimeException("Office for National Statistics returned no feature list for {$service}.");
        }
        if (count($features) !== 1) {
            throw new RuntimeException('Office for National Statistics returned '.count($features)." features named {$countyName} in {$service}.");
        }

        $feature = $features[0];
        $reportedName = $feature['properties'][$nameField] ?? null;
        if (!is_string($reportedName) || strcasecmp($reportedName, $countyName) !== 0) {
            throw new RuntimeException("Office for National Statistics returned a feature that is not {$countyName} in {$service}.");
        }

        $geometry = $feature['geometry'] ?? null;
        if (!is_array($geometry)) {
            throw new RuntimeException("Office for National Statistics returned {$countyName} without an outline in {$service}.");
        }

        return BoundaryOutline::inEnglandAndWales($geometry, "{$countyName} in {$service}");
    }

    private function assertQuery(string $service, string $nameField, string $countyName): void
    {
        if (!preg_match('/^[A-Za-z0-9_()]+$/', $service)) {
            throw new RuntimeException('The Office for National Statistics service name is not usable.');
        }
        if (!preg_match('/^[A-Z][A-Z0-9_]*$/', $nameField)) {
            throw new RuntimeException('The Office for National Statistics name field is not usable.');
        }
        if (!preg_match('/^[A-Za-z][A-Za-z \-]*$/', $countyName)) {
            throw new RuntimeException('The county name is not usable in an Office for National Statistics query.');
        }
    }
}
