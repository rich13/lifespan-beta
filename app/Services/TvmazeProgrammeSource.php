<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class TvmazeProgrammeSource
{
    public const KEY = 'tvmaze';

    public const DATA_SOURCE = 'tvmaze_episodes';

    private const BASE_URL = 'https://api.tvmaze.com';

    private const CACHE_TTL = 3600;

    /**
     * @return array<int, array<string, mixed>>
     */
    public function searchShows(string $query): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $cacheKey = 'tvmaze_show_search_' . md5(Str::lower($query));

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($query) {
            $payload = $this->getJson('/search/shows', ['q' => $query]);
            if (!is_array($payload)) {
                return [];
            }

            $shows = [];
            foreach ($payload as $row) {
                $show = is_array($row['show'] ?? null) ? $row['show'] : null;
                if ($show === null) {
                    continue;
                }

                $normalised = $this->normaliseShow($show);
                if ($normalised !== null) {
                    $shows[] = $normalised;
                }
            }

            return $shows;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function getShow(int $showId): array
    {
        $cacheKey = 'tvmaze_show_' . $showId;

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($showId) {
            $payload = $this->getJson('/shows/' . $showId);
            $show = $this->normaliseShow(is_array($payload) ? $payload : []);
            if ($show === null) {
                throw new \RuntimeException('TVmaze did not return a usable show.');
            }

            return $show;
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getEpisodes(int $showId): array
    {
        $cacheKey = 'tvmaze_show_episodes_' . $showId;

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($showId) {
            $payload = $this->getJson('/shows/' . $showId . '/episodes', ['specials' => 1]);
            if (!is_array($payload)) {
                return [];
            }

            $episodes = [];
            foreach ($payload as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $episode = $this->normaliseEpisode($row);
                if ($episode !== null) {
                    $episodes[] = $episode;
                }
            }

            return $episodes;
        });
    }

    /**
     * @param  array<string, mixed>  $show
     * @return array<string, mixed>|null
     */
    public function normaliseShow(array $show): ?array
    {
        $id = (int) ($show['id'] ?? 0);
        $name = trim((string) ($show['name'] ?? ''));
        if ($id < 1 || $name === '') {
            return null;
        }

        $network = $show['network']['name'] ?? ($show['webChannel']['name'] ?? null);
        $country = $show['network']['country']['name'] ?? ($show['webChannel']['country']['name'] ?? null);

        return [
            'source' => self::KEY,
            'source_id' => (string) $id,
            'name' => $name,
            'type' => $show['type'] ?? null,
            'language' => $show['language'] ?? null,
            'status' => $show['status'] ?? null,
            'premiered' => $show['premiered'] ?? null,
            'ended' => $show['ended'] ?? null,
            'network' => is_string($network) ? $network : null,
            'country' => is_string($country) ? $country : null,
            'url' => $show['url'] ?? ('https://www.tvmaze.com/shows/' . $id),
            'summary' => $this->plainText($show['summary'] ?? null),
            'image' => $show['image']['medium'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $episode
     * @return array<string, mixed>|null
     */
    public function normaliseEpisode(array $episode): ?array
    {
        $id = (int) ($episode['id'] ?? 0);
        $name = trim((string) ($episode['name'] ?? ''));
        if ($id < 1) {
            return null;
        }

        if ($name === '') {
            $name = 'Episode ' . $id;
        }

        return [
            'source' => self::KEY,
            'source_id' => (string) $id,
            'name' => $name,
            'season' => isset($episode['season']) ? (int) $episode['season'] : null,
            'number' => isset($episode['number']) ? (int) $episode['number'] : null,
            'airdate' => $episode['airdate'] ?? null,
            'airtime' => $episode['airtime'] ?? null,
            'runtime' => isset($episode['runtime']) ? (int) $episode['runtime'] : null,
            'url' => $episode['url'] ?? ('https://www.tvmaze.com/episodes/' . $id),
            'summary' => $this->plainText($episode['summary'] ?? null),
            'type' => $episode['type'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return mixed
     */
    private function getJson(string $path, array $query = [])
    {
        $response = Http::withHeaders([
            'User-Agent' => config('app.user_agent'),
            'Accept' => 'application/json',
        ])->timeout(20)->get(self::BASE_URL . $path, $query);

        if ($response->status() === 404) {
            throw new \RuntimeException('TVmaze could not find that show.');
        }

        if (!$response->successful()) {
            throw new \RuntimeException('TVmaze request failed (' . $response->status() . ').');
        }

        return $response->json();
    }

    private function plainText(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $text = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $text === '' ? null : $text;
    }
}
