<?php

namespace App\Services\MCP;

use Illuminate\Support\Facades\Log;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use Stringable;

/**
 * Forwards only error-level SDK messages, without context. The SDK logs tool
 * arguments (which may include message bodies) at debug level; those are dropped.
 */
class ErrorOnlyLogger extends AbstractLogger
{
    private const FORWARD = [LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        if (in_array($level, self::FORWARD, true)) {
            Log::error('[mcp] '.mb_substr((string) $message, 0, 500));
        }
    }
}
