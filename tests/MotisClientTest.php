<?php

declare(strict_types=1);

namespace MotisClient\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use MotisClient\DailyLimitReached;
use MotisClient\MotisClient;
use MotisClient\RequestRejected;
use PHPUnit\Framework\TestCase;

final class MotisClientTest extends TestCase
{
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];

    /** @param list<Response> $responses */
    private function client(array $responses, int $limit = 3): MotisClient
    {
        $this->history = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new MotisClient('https://motis.example', 'Test/1.0 (contact: test@example.org)', null, $limit, new Client(['handler' => $stack]));
    }

    private function plan(): Response
    {
        return new Response(200, [], json_encode(['itineraries' => [[
            'startTime' => '2026-12-15T05:00:00Z', 'endTime' => '2026-12-15T06:00:00Z',
            'legs' => [['mode' => 'REGIONAL_RAIL', 'routeShortName' => 'RE98', 'from' => ['name' => 'A'], 'to' => ['name' => 'B'],
                'startTime' => '2026-12-15T05:00:00Z', 'endTime' => '2026-12-15T06:00:00Z', 'realTime' => true]],
        ]]]));
    }

    public function test_requires_a_user_agent(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MotisClient('https://motis.example', ' ');
    }

    public function test_stop_id_accepts_transitous_format_and_sends_user_agent(): void
    {
        $c = $this->client([new Response(200, [], json_encode([['id' => 'de-DELFI_de:06611:200001', 'name' => 'Kassel Hbf']]))]);

        $this->assertSame('de-DELFI_de:06611:200001', $c->stopId('Kassel Hbf'));
        $this->assertStringContainsString('contact:', $this->history[0]['request']->getHeaderLine('User-Agent'));
        $this->assertStringContainsString('language=de', $this->history[0]['request']->getUri()->getQuery());
    }

    public function test_stop_lookup_is_cached(): void
    {
        $c = $this->client([new Response(200, [], json_encode([['id' => 'x-abc123']]))]);

        $c->stopId('Kassel Hbf');
        $c->stopId(' kassel hbf ');

        $this->assertCount(1, $this->history);
    }

    public function test_journeys_are_normalised_to_berlin_time_and_cached(): void
    {
        $c = $this->client([$this->plan()]);
        $time = new \DateTimeImmutable('2026-12-15 06:00', new \DateTimeZone('Europe/Berlin'));

        $first = $c->journeys('a1b', 'c2d', $time);
        $c->journeys('a1b', 'c2d', $time);

        $this->assertCount(1, $this->history);
        $this->assertSame('06:00', $first[0]['start']->format('H:i'));
        $this->assertTrue($first[0]['realtime']);
        $this->assertSame('RE98', $first[0]['legs'][0]['line']);
    }

    public function test_daily_limit_stops_further_requests(): void
    {
        $c = $this->client([$this->plan(), $this->plan(), $this->plan(), $this->plan()]);
        $time = new \DateTimeImmutable('2026-12-15 06:00', new \DateTimeZone('Europe/Berlin'));
        foreach ([1, 2, 3] as $i) {
            $c->journeys('a1b', 'c2d', $time->modify("+$i minutes"));
        }

        $this->expectException(DailyLimitReached::class);
        $c->journeys('a1b', 'c2d', $time->modify('+9 minutes'));
    }

    public function test_client_error_becomes_request_rejected(): void
    {
        $c = $this->client([new Response(400)]);

        $this->expectException(RequestRejected::class);
        $c->journeys('a1b', 'c2d', new \DateTimeImmutable('2026-12-15 06:00'));
    }
}
