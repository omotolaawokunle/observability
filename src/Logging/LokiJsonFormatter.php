<?php

namespace Lectern\Observability\Logging;

use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;

/**
 * One JSON object per line. Tracing fields that Laravel's Context adds (request_id,
 * user_id, job_class...) sit at the top level, so a Loki query can filter on them
 * directly: {project="x"} | json | user_id="...". Exceptions keep their stack trace.
 */
class LokiJsonFormatter extends JsonFormatter
{
    public function __construct()
    {
        parent::__construct(self::BATCH_MODE_NEWLINES, false, false, true);
    }

    public function format(LogRecord $record): string
    {
        $normalized = $this->normalize($record->toArray());

        $line = [
            'message' => $normalized['message'],
            'level' => strtolower($record->level->getName()),
            'channel' => $normalized['channel'],
        ];

        foreach ((array) ($normalized['extra'] ?? []) as $key => $value) {
            $line[$key] ??= $value;
        }

        if (($normalized['context'] ?? []) !== []) {
            $line['context'] = $normalized['context'];
        }

        return $this->toJson($line, true);
    }
}
