<?php

namespace App\Services\BoundaryHistory;

use App\Models\Span;

class HertfordshireBoundaryHistory implements BoundaryHistoryPlan
{
    public const WIKIDATA_ID = 'Q3410';

    public function appliesTo(Span $place): bool
    {
        if ($place->type_id !== 'place' || $place->geospatial()->getWikidataId() !== self::WIKIDATA_ID) {
            return false;
        }

        $osm = $place->getOsmData();
        $canonical = is_array($osm) ? ($osm['canonical_name'] ?? null) : null;
        $namedHertfordshire = $place->name === 'Hertfordshire' || $canonical === 'Hertfordshire';

        return $namedHertfordshire && $this->inEngland(is_array($osm) ? $osm : null);
    }

    public function snapshots(): array
    {
        return [
            $this->ons(
                'ons-1961',
                'Counties_Dec_1961_in_England_and_Wales_BFC_Boundaries_2022',
                'CTY61NM',
                '1956-08-13',
                '1965-03-31',
                '1961-04-23',
                'administrative_county',
                'Part of Arlesey transferred from Bedfordshire',
                'Ends the day before the London Government Act 1963',
                ['Licence unstated by the Office for National Statistics.']
            ),
            $this->ons(
                'ons-1971',
                'Administrative_Counties_1971_Boundaries_EW',
                'CTY71NM',
                '1965-04-01',
                '1989-03-31',
                '1971-04-25',
                'administrative_county',
                'London Government Act 1963: Potters Bar gained, Barnet and East Barnet lost',
                'Ends the day before the 1989 county boundary orders',
                [
                    'Licence unstated by the Office for National Statistics.',
                    'From 1 April 1974 the same outline continues as the non-metropolitan county.',
                ]
            ),
            $this->ons(
                'ons-1991',
                'CTY_1991_EW',
                'CTY91NM',
                '1991-04-01',
                '1993-03-31',
                '1991-04-21',
                'non_metropolitan_county',
                'Buckinghamshire, Hertfordshire, Northamptonshire and Oxfordshire (County Boundaries) Order 1991',
                'Ends the day before the 1993 county boundary orders',
                ['Licence unstated by the Office for National Statistics.']
            ),
            [
                'key' => 'osm-current',
                'kind' => 'imported',
                'start' => '1994-04-01',
                'end' => null,
                'source' => 'OpenStreetMap',
                'source_date' => null,
                'licence' => 'ODbL',
                'border_type' => 'non_metropolitan_county',
                'method' => 'direct',
                'start_event' => 'Essex, Greater London and Hertfordshire (County and London Borough Boundaries) Order 1993',
                'end_event' => null,
                'flags' => [],
            ],
        ];
    }

    public function gaps(): array
    {
        return [
            $this->gap(null, '1844-10-19', 'Detached parts are still in place. No open snapshot, and the historic-county outline belongs to Wikidata Q67532100.'),
            $this->gap('1844-10-20', '1883-03-24', 'Counties (Detached Parts) Act 1844. The transfers are parts of parishes.'),
            $this->gap('1883-03-25', '1885-03-24', 'Parts of Drayton Beauchamp and Marsworth.'),
            $this->gap('1885-03-25', '1888-03-23', 'Part of Edlesborough.'),
            $this->gap('1888-03-24', '1889-03-31', 'Part of Edlesborough.'),
            $this->gap('1889-04-01', '1895-09-29', 'Monken Hadley and parts of Enfield and South Mimms.'),
            $this->gap('1895-09-30', '1896-09-29', 'Nettleden and part of Ivinghoe.'),
            $this->gap('1896-09-30', '1897-09-29', 'Parts of Royston, Bassingbourn, Kneesworth and Melbourn. Wikipedia dates the South Mimms order 31 September 1896, which is not a day.'),
            $this->gap('1897-09-30', '1900-09-30', 'Parts of Houghton Regis and Shillington.'),
            $this->gap('1900-10-01', '1907-03-31', 'Exchange of parts of parishes with Buckinghamshire.'),
            $this->gap('1907-04-01', '1926-09-30', 'The 1911 and 1921 administrative-county snapshots are in the Great Britain Historical GIS. This import does not fetch that file.'),
            $this->gap('1926-10-01', '1934-09-17', 'The 1931 administrative-county snapshot is in the Great Britain Historical GIS. This import does not fetch that file.'),
            $this->gap('1934-09-18', '1935-03-31', 'The boundary with Essex was redrawn along a watercourse.'),
            $this->gap('1935-04-01', '1947-09-27', 'Parts of Eastwick and Gilston. No snapshot covers this version.'),
            $this->gap('1947-09-28', '1956-08-12', 'The 1951 administrative-county snapshot is in the Great Britain Historical GIS. This import does not fetch that file.'),
            $this->gap('1989-04-01', '1991-03-31', 'No census falls in this version. The April 1991 outline belongs to the following version.'),
            $this->gap('1993-04-01', '1994-03-31', 'Parts of parishes along the Greater London and Essex boundaries. No snapshot covers this version.'),
        ];
    }

    public function notes(): array
    {
        return [
            'OpenHistoricalMap has no administrative boundary for Wikidata Q3410. This import does not search it.',
            'The 5 April 1981 county outline is another snapshot of 1 April 1965 to 31 March 1989. It was not fetched. The 25 April 1971 outline is the one stored.',
            'The December 2024 Office for National Statistics outline was not fetched. From 1 April 1994 the map uses the OpenStreetMap outline already stored on the place.',
            'Registration counties and the historic county (Wikidata Q67532100) are different places and are not attached here.',
        ];
    }

    private function ons(
        string $key,
        string $service,
        string $nameField,
        string $start,
        string $end,
        string $sourceDate,
        string $borderType,
        string $startEvent,
        string $endEvent,
        array $flags
    ): array {
        return [
            'key' => $key,
            'kind' => 'ons',
            'service' => $service,
            'name_field' => $nameField,
            'county_name' => 'Hertfordshire',
            'start' => $start,
            'end' => $end,
            'source' => 'Office for National Statistics',
            'source_url' => 'https://services1.arcgis.com/ESMARspQHYMw9BZ9/arcgis/rest/services/'.$service.'/FeatureServer',
            'source_date' => $sourceDate,
            'licence' => 'unstated (ONS)',
            'border_type' => $borderType,
            'method' => 'direct',
            'start_event' => $startEvent,
            'end_event' => $endEvent,
            'flags' => $flags,
        ];
    }

    private function gap(?string $start, ?string $end, string $reason): array
    {
        return [
            'start' => $start,
            'end' => $end,
            'reason' => $reason,
        ];
    }

    private function inEngland(?array $osm): bool
    {
        $address = is_array($osm) ? ($osm['address'] ?? null) : null;
        if (!is_array($address)) {
            return false;
        }

        return ($address['state'] ?? null) === 'England'
            || ($address['ISO3166-2-lvl4'] ?? null) === 'GB-ENG';
    }
}
