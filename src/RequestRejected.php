<?php

declare(strict_types=1);

namespace MotisClient;

/** The server answered with a 4xx status (e.g. the day is outside the loaded timetable). */
final class RequestRejected extends MotisException
{
    public function __construct(public readonly int $status)
    {
        parent::__construct('MOTIS answered with status '.$status.'.');
    }
}
