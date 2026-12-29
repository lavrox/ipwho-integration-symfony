<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Closure;
use Ipwho\Symfony\Event\CountryRefusedEvent;
use Ipwho\Symfony\Event\LookupFailedEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;

final class TestListener
{
    public static ?Closure $onFailure = null;

    public static ?Closure $onRefusal = null;

    public static ?Closure $onRequest = null;

    public function request(RequestEvent $event): void
    {
        if (self::$onRequest !== null) {
            (self::$onRequest)($event);
        }
    }

    public function failed(LookupFailedEvent $event): void
    {
        if (self::$onFailure !== null) {
            (self::$onFailure)($event);
        }
    }

    public function refused(CountryRefusedEvent $event): void
    {
        if (self::$onRefusal !== null) {
            (self::$onRefusal)($event);
        }
    }
}
