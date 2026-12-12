<?php

declare(strict_types=1);

namespace MotisClient;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\SimpleCache\CacheInterface;

/**
 * Minimal client for the MOTIS 2 API (https://api.transitous.org or your own instance).
 *
 * Built to follow the Transitous usage policy (https://transitous.org/api/):
 *  - a User-Agent with application name, version and a way of contact is mandatory,
 *  - journey requests (/plan) are capped per day and cached,
 *  - stop lookups are cached for a week.
 * Attribution is up to your application: link https://transitous.org/sources/ visibly.
 */
final class MotisClient
{
    private const STOP_ID = '/^[A-Za-z0-9][A-Za-z0-9_.:\-]{2,119}$/';

    private readonly ClientInterface $http;

    private readonly CacheInterface $cache;

    /**
     * @param  string  $userAgent  e.g. "MyApp/1.0 (private, non-commercial; contact: you@example.org)"
     * @param  int  $dailyPlanLimit  maximum journey requests per UTC day (0 = no requests at all)
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $userAgent,
        ?CacheInterface $cache = null,
        private readonly int $dailyPlanLimit = 300,
        ?ClientInterface $http = null,
        private readonly int $planCacheSeconds = 120,
        private readonly string $transitModes = 'REGIONAL_RAIL,SUBURBAN,SUBWAY',
        private readonly string $timezone = 'Europe/Berlin',
    ) {
        if (trim($userAgent) === '') {
            throw new \InvalidArgumentException('A User-Agent with name, version and contact is required by Transitous.');
        }
        $this->http = $http ?? new Client(['timeout' => 8]);
        $this->cache = $cache ?? new MemoryCache;
    }

    /** First stop id that matches the name, or null. Cached for 7 days. */
    public function stopId(string $name): ?string
    {
        $key = 'motis.stop.'.sha1(mb_strtolower(trim($name)));
        $known = $this->cache->get($key);
        if (is_string($known)) {
            return $known;
        }

        $hits = $this->get('/api/v1/geocode', ['text' => $name, 'type' => 'STOP', 'language' => 'de']);
        foreach ($hits as $hit) {
            if (is_array($hit) && is_string($hit['id'] ?? null) && preg_match(self::STOP_ID, $hit['id']) === 1) {
                $this->cache->set($key, $hit['id'], 7 * 86400);

                return $hit['id'];
            }
        }

        return null;
    }

    /**
     * Journeys from A to B. With $arrival = true, $time is the arrival time (last journey before it).
     *
     * @return list<array{start: DateTimeImmutable, end: DateTimeImmutable, realtime: bool, legs: list<array<string, mixed>>}>
     *
     * @throws DailyLimitReached
     * @throws RequestRejected
     * @throws MotisException
     */
    public function journeys(string $fromStopId, string $toStopId, DateTimeInterface $time, bool $arrival = false): array
    {
        $query = [
            'fromPlace' => $fromStopId,
            'toPlace' => $toStopId,
            'time' => DateTimeImmutable::createFromInterface($time)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'arriveBy' => $arrival ? 'true' : 'false',
            'numItineraries' => 6,
            'transitModes' => $this->transitModes,
        ];

        $key = 'motis.plan.'.sha1(json_encode($query, JSON_THROW_ON_ERROR));
        $itineraries = $this->cache->get($key);
        if (! is_array($itineraries)) {
            $this->countRequest();
            $itineraries = (array) ($this->get('/api/v5/plan', $query)['itineraries'] ?? []);
            $this->cache->set($key, $itineraries, $this->planCacheSeconds);
        }

        $tz = new DateTimeZone($this->timezone);
        $out = [];
        foreach ($itineraries as $i) {
            if (! is_array($i) || ! isset($i['startTime'], $i['endTime'])) {
                continue;
            }
            $legs = [];
            foreach ((array) ($i['legs'] ?? []) as $l) {
                if (! is_array($l) || ! isset($l['startTime'], $l['endTime'])) {
                    continue 2; // incomplete journey: skip it instead of failing the whole call
                }
                $legs[] = [
                    'mode' => (string) ($l['mode'] ?? ''),
                    'line' => (string) ($l['routeShortName'] ?? ''),
                    'from' => (string) ($l['from']['name'] ?? ''),
                    'to' => (string) ($l['to']['name'] ?? ''),
                    'departure' => (new DateTimeImmutable($l['startTime']))->setTimezone($tz),
                    'arrival' => (new DateTimeImmutable($l['endTime']))->setTimezone($tz),
                    'scheduledDeparture' => (new DateTimeImmutable($l['scheduledStartTime'] ?? $l['startTime']))->setTimezone($tz),
                    'scheduledArrival' => (new DateTimeImmutable($l['scheduledEndTime'] ?? $l['endTime']))->setTimezone($tz),
                    'realtime' => ($l['realTime'] ?? false) === true,
                ];
            }
            $out[] = [
                'start' => (new DateTimeImmutable($i['startTime']))->setTimezone($tz),
                'end' => (new DateTimeImmutable($i['endTime']))->setTimezone($tz),
                'realtime' => in_array(true, array_column($legs, 'realtime'), true),
                'legs' => $legs,
            ];
        }

        return $out;
    }

    // ponytail: get+set is not atomic; with parallel workers the cap can be exceeded by a few requests.
    private function countRequest(): void
    {
        $key = 'motis.plan.count.'.gmdate('Y-m-d');
        $n = (int) $this->cache->get($key, 0);
        if ($n >= $this->dailyPlanLimit) {
            throw new DailyLimitReached;
        }
        $this->cache->set($key, $n + 1, 86400);
    }

    /** @return array<mixed> */
    private function get(string $path, array $query): array
    {
        try {
            $response = $this->http->request('GET', rtrim($this->baseUrl, '/').$path, [
                'query' => $query,
                'headers' => ['User-Agent' => $this->userAgent, 'Accept' => 'application/json'],
                'http_errors' => false,
            ]);
        } catch (GuzzleException $e) {
            throw new MotisException('MOTIS is not reachable ('.$e::class.').', 0, $e);
        }

        $status = $response->getStatusCode();
        if ($status >= 400 && $status < 500) {
            throw new RequestRejected($status);
        }
        if ($status >= 500) {
            throw new MotisException('MOTIS answered with status '.$status.'.');
        }

        return (array) json_decode((string) $response->getBody(), true);
    }
}
