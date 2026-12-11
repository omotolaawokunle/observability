<?php

namespace Lectern\Observability\Logging;

use Monolog\Formatter\FormatterInterface;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Level;
use Monolog\LogRecord;

/**
 * Buffers log lines and pushes them to Loki in one request when the request, job or
 * command ends, or when the buffer fills. Pushing per line made every log call wait
 * on Loki, up to the timeout each time Loki was slow.
 */
class LokiHandler extends AbstractProcessingHandler
{
    /** @var array<int, self> */
    protected static array $instances = [];

    /** @var array<string, list<array{0: string, 1: string}>> lines per level */
    protected array $buffer = [];

    protected int $buffered = 0;

    public function __construct(
        protected string $endpoint,
        protected array $labels = [],
        int|string|Level $level = Level::Debug,
        bool $bubble = true,
        protected int $bufferLimit = 100,
        protected float $timeout = 2.0,
    ) {
        parent::__construct($level, $bubble);

        static::$instances[spl_object_id($this)] = $this;
    }

    /**
     * Pushes every live handler's buffer; called at the end of each request, job and command.
     */
    public static function flushAll(): void
    {
        foreach (static::$instances as $handler) {
            $handler->flush();
        }
    }

    protected function write(LogRecord $record): void
    {
        $level = strtolower($record->level->getName());

        $this->buffer[$level][] = [
            sprintf('%d%09d', $record->datetime->getTimestamp(), (int) $record->datetime->format('u') * 1000),
            (string) $record->formatted,
        ];

        if (++$this->buffered >= $this->bufferLimit) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if ($this->buffered === 0) {
            return;
        }

        $streams = [];
        foreach ($this->buffer as $level => $values) {
            $streams[] = [
                'stream' => array_merge($this->labels, ['level' => $level]),
                'values' => $values,
            ];
        }

        $this->buffer = [];
        $this->buffered = 0;

        $this->push(json_encode(['streams' => $streams], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    protected function push(string $payload): void
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n",
                'content' => $payload,
                'timeout' => $this->timeout,
                'ignore_errors' => true,
            ],
        ]);

        @file_get_contents(rtrim($this->endpoint, '/').'/loki/api/v1/push', false, $context);
    }

    public function close(): void
    {
        $this->flush();
        unset(static::$instances[spl_object_id($this)]);

        parent::close();
    }

    public function reset(): void
    {
        $this->flush();

        parent::reset();
    }

    protected function getDefaultFormatter(): FormatterInterface
    {
        return new LokiJsonFormatter;
    }
}
