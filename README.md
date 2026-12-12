# motis-transitous-client

A small PHP client for [MOTIS 2](https://github.com/motis-project/motis) and the public
[Transitous](https://transitous.org) API: look up a stop by name and search journeys, with the
courtesy features the Transitous usage policy asks for.

- **User-Agent required** (application name, version, contact) – the constructor refuses an empty one.
- **Daily cap** for journey requests (`/api/v5/plan`, default 300 per UTC day) → `DailyLimitReached` instead of hammering the service.
- **Caching** (PSR-16): journeys 120 s, stop lookups 7 days. Without a cache you get an in-process one.
- Stop ids in the Transitous format (`de-DELFI_de:…`) and from your own MOTIS are both accepted.
- Times come back as `DateTimeImmutable` in `Europe/Berlin` (configurable).

```php
use MotisClient\MotisClient;

$motis = new MotisClient(
    baseUrl: 'https://api.transitous.org',
    userAgent: 'MyApp/1.0 (private, non-commercial; contact: you@example.org)',
    dailyPlanLimit: 300,
);

$from = $motis->stopId('Kassel Hbf');
$to = $motis->stopId('Frankfurt (Main) Hbf');
$journeys = $motis->journeys($from, $to, new DateTimeImmutable('tomorrow 07:00'));
```

## Please follow the Transitous rules

Read <https://transitous.org/api/> yourself. In short: open-source and non-commercial use, keep the load light
(they ask to talk to them before sending more than 720 `/plan` requests per 24 h), send a contact in the
User-Agent, and **link <https://transitous.org/sources/> visibly in your application** (attribution is
your application's job, not this library's). Transitous is best effort and may stop serving any consumer at any time.

This project is not affiliated with Transitous or MOTIS.

## Development

```
composer install
composer test
```

## License

MIT, see [LICENSE](LICENSE).
