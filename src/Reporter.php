<?php

declare(strict_types=1);

namespace Ipwho\Symfony;

use Ipwho\Symfony\Event\LookupFailedEvent;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

/** Logs a failed lookup and dispatches LookupFailedEvent. It does not throw. */
final class Reporter
{
    public function __construct(
        private readonly ?LoggerInterface $logger = null,
        private readonly ?EventDispatcherInterface $dispatcher = null,
    ) {}

    public function report(string $code, ?int $status, string $message): void
    {
        // Neither a broken logger nor a failing listener may break the request.
        try {
            $this->logger?->warning($message);
        } catch (Throwable) {
        }

        try {
            $this->dispatcher?->dispatch(new LookupFailedEvent($code, $status, $message));
        } catch (Throwable) {
        }
    }
}
