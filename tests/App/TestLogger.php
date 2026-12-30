<?php

declare(strict_types=1);

namespace Ipwho\Symfony\Tests\App;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Throwable;

final class TestLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, exception: ?Throwable}> */
    public static array $records = [];

    public static bool $broken = false;

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (self::$broken && str_starts_with((string) $message, 'ipwho:')) {
            throw new RuntimeException('logger down');
        }

        $exception = $context['exception'] ?? null;

        self::$records[] = [
            'level' => $level,
            'message' => (string) $message,
            'exception' => $exception instanceof Throwable ? $exception : null,
        ];
    }

    /** @return list<string> */
    public static function ours(): array
    {
        return array_values(array_filter(
            array_column(self::$records, 'message'),
            static fn (string $message) => str_starts_with($message, 'ipwho:'),
        ));
    }
}
