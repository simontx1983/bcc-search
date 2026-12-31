<?php
/** bcc-core's Logger, keeping its lines for the test. Load it only in a separate process. */

declare(strict_types=1);

namespace BCC\Core\Log;

if (!class_exists(__NAMESPACE__ . '\\Logger', false)) {
    final class Logger
    {
        /** @var list<array{string, string, array<string, mixed>}> */
        public static array $lines = [];

        /** @param array<string, mixed> $context */
        public static function error(string $message, array $context = []): void
        {
            self::$lines[] = ['error', $message, $context];
        }

        /** @param array<string, mixed> $context */
        public static function warning(string $message, array $context = []): void
        {
            self::$lines[] = ['warning', $message, $context];
        }
    }
}
