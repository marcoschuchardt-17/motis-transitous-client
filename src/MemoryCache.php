<?php

declare(strict_types=1);

namespace MotisClient;

use Psr\SimpleCache\CacheInterface;

/** Per-process fallback cache so the client works without any setup. Pass a real PSR-16 cache in production. */
final class MemoryCache implements CacheInterface
{
    /** @var array<string, array{0: mixed, 1: int}> */
    private array $items = [];

    public function get(string $key, mixed $default = null): mixed
    {
        $item = $this->items[$key] ?? null;
        if ($item === null || $item[1] < time()) {
            unset($this->items[$key]);

            return $default;
        }

        return $item[0];
    }

    public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
    {
        $seconds = $ttl instanceof \DateInterval ? (new \DateTimeImmutable('@0'))->add($ttl)->getTimestamp() : ($ttl ?? 86400);
        $this->items[$key] = [$value, time() + $seconds];

        return true;
    }

    public function delete(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $k) {
            yield $k => $this->get($k, $default);
        }
    }

    public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
    {
        foreach ($values as $k => $v) {
            $this->set($k, $v, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $k) {
            $this->delete($k);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }
}
