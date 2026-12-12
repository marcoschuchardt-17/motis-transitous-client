<?php

declare(strict_types=1);

namespace MotisClient;

/** The configured daily cap of journey requests is used up; try again tomorrow. */
final class DailyLimitReached extends MotisException
{
    public function __construct()
    {
        parent::__construct('Daily limit for journey requests reached.');
    }
}
