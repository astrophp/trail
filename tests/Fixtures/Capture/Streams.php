<?php

namespace Astro\Trail\Tests\Fixtures\Capture;

use Astro\Trail\Tests\Fixtures\Agents\AssistantAgent;
use Astro\Trail\Tests\Fixtures\Sdk\FakeAnthropic;
use Astro\Trail\Tests\Fixtures\Tools\LookupTool;
use RuntimeException;
use Throwable;

/**
 * Helpers for tests of streamed runs.
 */
final class Streams
{
    /**
     * Iterate a stream and return the class names of the events the consumer received and the
     * exception that ended the iteration, if any. Stops after $stopAfter events when given.
     *
     * @param  iterable<mixed>  $stream
     * @return array{list<string>, ?Throwable}
     */
    public static function drain(iterable $stream, ?int $stopAfter = null): array
    {
        $received = [];

        try {
            foreach ($stream as $event) {
                $received[] = class_basename($event);

                if ($stopAfter !== null && count($received) === $stopAfter) {
                    return [$received, null];
                }
            }
        } catch (Throwable $exception) {
            return [$received, $exception];
        }

        return [$received, null];
    }

    /**
     * Iterate a stream and stop once the consumer received the given event, named by its class, for
     * the $occurrence-th time. The point is the same whatever else a release of the SDK streams before it.
     *
     * @param  iterable<mixed>  $stream
     */
    public static function drainUntil(iterable $stream, string $event, int $occurrence = 1): void
    {
        $seen = 0;

        foreach ($stream as $received) {
            if (class_basename($received) === $event && ++$seen === $occurrence) {
                return;
            }
        }

        throw new RuntimeException("The stream ended after {$seen} [{$event}] events, before number {$occurrence}.");
    }

    /**
     * Start a run that calls one tool and then answers, read it until the $occurrence-th $event and
     * abandon it. Every reference to the response is dropped when this returns. Returns the invocation id.
     */
    public static function abandonedAt(string $event, int $occurrence = 1): string
    {
        FakeAnthropic::script([
            FakeAnthropic::toolUse([['id' => 'toolu_1', 'name' => 'lookup', 'input' => ['query' => 'x']]], text: 'Let me look'),
            FakeAnthropic::text('Done now'),
        ]);

        $stream = (new AssistantAgent([new LookupTool]))->stream('Hi', model: FakeAnthropic::MODEL);

        self::drainUntil($stream, $event, $occurrence);

        return $stream->invocationId;
    }
}
