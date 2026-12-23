<?php

declare(strict_types = 1);
namespace Rebing\GraphQL\Support\Subscriptions;

use Generator;
use GraphQL\Error\DebugFlag;
use GraphQL\Error\Error;
use GraphQL\Executor\ExecutionResult;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use JsonException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The results of a subscription delivered as GraphQL over Server-Sent Events,
 * "distinct connections mode".
 *
 * If converted like a regular result, it contains an error telling so.
 *
 * @see https://github.com/enisdenjo/graphql-sse/blob/master/PROTOCOL.md
 */
class EventStream extends ExecutionResult
{
    private const CONTENT_TYPE = 'text/event-stream';

    /**
     * @param Generator<int,ExecutionResult|null,mixed,bool> $results Yields `null` when idle and returns whether the subscription
     *                                                                is completed; otherwise the client should subscribe again
     * @param int $keepAlive Seconds without any output after which a keep-alive is sent
     */
    public function __construct(
        private readonly Generator $results,
        private readonly int $keepAlive,
    ) {
        parent::__construct();
    }

    public function toArray(int $debug = DebugFlag::NONE): array
    {
        $this->errors = [new Error('This subscription requires an individual request accepting "text/event-stream"')];

        return parent::toArray($debug);
    }

    /**
     * Whether the client explicitly lists event streams, regardless of the preference.
     */
    public static function isAcceptedBy(Request $request): bool
    {
        return \in_array(self::CONTENT_TYPE, $request->getAcceptableContentTypes(), true);
    }

    /**
     * Whether even a single result should be sent as event stream. Some clients
     * list it for every operation, but after JSON.
     */
    public static function isPreferredBy(Request $request): bool
    {
        return self::CONTENT_TYPE === ($request->getAcceptableContentTypes()[0] ?? null);
    }

    /**
     * @param array<string,string> $headers
     */
    public static function toResponse(ExecutionResult $result, array $headers = [], int $jsonOptions = 0): StreamedResponse
    {
        return new StreamedResponse(
            static function () use ($result, $jsonOptions): void {
                if ($result instanceof self) {
                    try {
                        $result->send($jsonOptions);
                    } catch (Throwable $exception) {
                        self::sendFailure($exception);
                        self::sendComplete();
                    }

                    return;
                }

                self::sendNext($result, $jsonOptions);
                self::sendComplete();
            },
            200,
            array_merge($headers, [
                'Content-Type' => self::CONTENT_TYPE . '; charset=utf-8',
                'Cache-Control' => 'no-cache',
                // Disables response buffering in nginx
                'X-Accel-Buffering' => 'no',
            ]),
        );
    }

    private function send(int $jsonOptions): void
    {
        if (\function_exists('set_time_limit')) {
            @set_time_limit(0); // @phpstan-ignore theCodingMachineSafe.function (best effort)
        }

        // Some browsers only consider the connection open after the first bytes
        self::sendKeepAlive();
        $lastOutput = microtime(true);

        foreach ($this->results as $result) {
            if (null !== $result) {
                self::sendNext($result, $jsonOptions);
                $lastOutput = microtime(true);
            } elseif (microtime(true) - $lastOutput >= $this->keepAlive) {
                // Also the only way for PHP to notice that the client is gone
                self::sendKeepAlive();
                $lastOutput = microtime(true);
            }

            if (connection_aborted()) {
                return;
            }
        }

        // Without "complete" clients know they have to reconnect
        if ($this->results->getReturn()) {
            self::sendComplete();
        }
    }

    private static function sendNext(ExecutionResult $result, int $jsonOptions): void
    {
        // Line breaks would terminate the `data` field
        try {
            $json = json_encode($result->toArray(), ($jsonOptions & ~JSON_PRETTY_PRINT) | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            // Only affects this result, not the subscription
            self::sendFailure($exception);

            return;
        }

        self::write("event: next\ndata: $json\n\n");
    }

    private static function sendFailure(Throwable $exception): void
    {
        /** @var ExceptionHandler $handler */
        $handler = app()->make(ExceptionHandler::class);
        $handler->report($exception);

        self::write('event: next' . "\n" . 'data: {"errors":[{"message":"Internal server error"}]}' . "\n\n");
    }

    private static function sendComplete(): void
    {
        // The empty `data` is required by the `EventSource` of browsers
        self::write("event: complete\ndata: \n\n");
    }

    private static function sendKeepAlive(): void
    {
        self::write(":\n\n");
    }

    private static function write(string $message): void
    {
        echo $message;

        if (ob_get_level() > 0) {
            \Safe\ob_flush();
        }

        flush();
    }
}
