<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Event;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusData;
use OpenTelemetry\SDK\Trace\StatusDataInterface;
use Throwable;

/**
 * What of a span is exported: the listed attributes, a status without its description, no links, and exception events
 * without the message. The name is the instrumentation's own (route pattern, command, job), so it stays.
 */
final readonly class RedactedSpanData implements SpanDataInterface
{
    /**
     * The attributes of the instrumentations of `lsr/otel`. Their values are route patterns, class, command and job
     * names, outcomes and counts. Anything else (a path, a query, SQL, a key) is dropped.
     */
    private const array ATTRIBUTES = [
        'console.command'                     => true,
        'console.exit_code.class'             => true,
        'db.operation.name'                   => true,
        'db.response.returned_rows'           => true,
        'db.system.name'                      => true,
        'error.type'                          => true,
        'exception.type'                      => true,
        'http.request.method'                 => true,
        'http.response.status_code'           => true,
        'http.route'                          => true,
        'lsr.auth.operation'                  => true,
        'lsr.auth.outcome'                    => true,
        'lsr.cache.generated_count'           => true,
        'lsr.cache.hit_count'                 => true,
        'lsr.cache.item_count'                => true,
        'lsr.cache.miss_count'                => true,
        'lsr.cache.operation'                 => true,
        'lsr.cqrs.command'                    => true,
        'lsr.db.connection.name'              => true,
        'lsr.db.outcome'                      => true,
        'lsr.operation.outcome'               => true,
        'lsr.request.outcome'                 => true,
        'lsr.request.source'                  => true,
        'lsr.request.target_class'            => true,
        'lsr.request.validation_error_count'  => true,
        'lsr.routing.outcome'                 => true,
        'lsr.routing.route.name'              => true,
        'lsr.scheduler.kind'                  => true,
        'lsr.scheduler.name'                  => true,
        'messaging.destination.name'          => true,
        'messaging.operation.name'            => true,
        'messaging.operation.type'            => true,
        'messaging.system'                    => true,
    ];

    /** A frame as the SDK writes it: `at Name.space.Class.method(File.php:12)` */
    private const string FRAME = '/^\tat (?:(?<class>[A-Za-z_]\w*(?:\.[A-Za-z_]\w*)*)\.)?(?<function>\{closure.*\}|\{main\}|[A-Za-z_]\w*)'
        . '\((?:(?<file>[^()\/]+\.php)(?::(?<line>\d{1,6}))?|Unknown Source)\)$/D';

    /** What a frame without a class may call besides a function */
    private const array CONSTRUCTS = ['{closure}', '{main}', 'include', 'include_once', 'require', 'require_once', 'eval'];

    public function __construct(private SpanDataInterface $span) {
    }

    /** @return list<EventInterface> */
    public function getEvents(): array {
        $events = [];
        foreach ($this->span->getEvents() as $event) {
            $all = $event->getAttributes()->toArray();
            $attributes = array_intersect_key($all, self::ATTRIBUTES);
            if (isset($all['exception.type'], $all['exception.stacktrace'])
                && is_string($all['exception.type']) && is_string($all['exception.stacktrace'])) {
                $attributes['exception.stacktrace'] = self::stackTrace($all['exception.type'], $all['exception.stacktrace']);
            }
            $events[] = new Event($event->getName(), $event->getEpochNanos(), Attributes::create($attributes));
        }
        return $events;
    }

    /** The class and the frames, the causes with theirs; the lines of the messages are dropped */
    private static function stackTrace(string $type, string $trace): string {
        $files = array_flip(array_map(basename(...), get_included_files()));
        $lines = [$type];
        foreach (explode("\n", $trace) as $line) {
            $frame = self::frame($line, $files);
            if ($frame !== null) {
                $lines[] = $frame;
            } elseif (preg_match('/^Caused by: ([A-Za-z_][\w.]*)(?=:|$)/', $line, $cause) === 1
                && is_a(str_replace('.', '\\', $cause[1]), Throwable::class, true)) {
                $lines[] = $cause[0];
            }
        }
        return implode("\n", $lines);
    }

    /**
     * A frame written from the class, function and file PHP has loaded, null for any other line. Of a closure only that
     * it is one.
     *
     * @param array<string,int> $files Names of the files PHP has loaded, as keys
     */
    private static function frame(string $line, array $files): ?string {
        if (preg_match('/^\t\.\.\. \d{1,4} more$/D', $line) === 1) {
            return $line;
        }
        if (preg_match(self::FRAME, $line, $frame, PREG_UNMATCHED_AS_NULL) !== 1) {
            return null;
        }
        $class = $frame['class'] ?? '';
        $function = str_starts_with($frame['function'], '{closure') ? '{closure}' : $frame['function'];
        if ( ! self::exists(str_replace('.', '\\', $class), $function)) {
            return null;
        }
        $source = 'Unknown Source';
        if (isset($frame['file'], $files[$frame['file']])) {
            $source = $frame['file'] . (isset($frame['line']) ? ':' . $frame['line'] : '');
        }
        return "\tat " . ($class === '' ? '' : $class . '.') . $function . '(' . $source . ')';
    }

    private static function exists(string $class, string $function): bool {
        if ($class === '') {
            return in_array($function, self::CONSTRUCTS, true) || function_exists($function);
        }
        // The classes of a trace are loaded already: no autoloading
        if (class_exists($class, false) || trait_exists($class, false)) {
            return $function === '{closure}' || method_exists($class, $function);
        }
        // A namespaced function is written like a method: `Name.space.function`
        return function_exists($class . '\\' . $function);
    }

    public function getName(): string {
        return $this->span->getName();
    }

    public function getKind(): int {
        return $this->span->getKind();
    }

    public function getContext(): SpanContextInterface {
        return $this->span->getContext();
    }

    public function getParentContext(): SpanContextInterface {
        return $this->span->getParentContext();
    }

    public function getTraceId(): string {
        return $this->span->getTraceId();
    }

    public function getSpanId(): string {
        return $this->span->getSpanId();
    }

    public function getParentSpanId(): string {
        return $this->span->getParentSpanId();
    }

    public function getStatus(): StatusDataInterface {
        return match ($this->span->getStatus()->getCode()) {
            StatusCode::STATUS_ERROR => StatusData::error(),
            StatusCode::STATUS_OK    => StatusData::ok(),
            default                  => StatusData::unset(),
        };
    }

    public function getStartEpochNanos(): int {
        return $this->span->getStartEpochNanos();
    }

    /** @return AttributesInterface<string, mixed> */
    public function getAttributes(): AttributesInterface {
        return Attributes::create(array_intersect_key($this->span->getAttributes()->toArray(), self::ATTRIBUTES));
    }

    /** @return list<LinkInterface> */
    public function getLinks(): array {
        return [];
    }

    public function getEndEpochNanos(): int {
        return $this->span->getEndEpochNanos();
    }

    public function hasEnded(): bool {
        return $this->span->hasEnded();
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface {
        return $this->span->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo {
        return $this->span->getResource();
    }

    public function getTotalDroppedEvents(): int {
        return $this->span->getTotalDroppedEvents();
    }

    public function getTotalDroppedLinks(): int {
        return $this->span->getTotalDroppedLinks();
    }

}
