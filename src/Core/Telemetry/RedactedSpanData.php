<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\Event;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusDataInterface;

/** A span whose exception events are redacted; everything else is the span's own */
final readonly class RedactedSpanData implements SpanDataInterface
{
    public function __construct(private SpanDataInterface $span) {
    }

    /** @return list<EventInterface> */
    public function getEvents(): array {
        $events = [];
        foreach ($this->span->getEvents() as $event) {
            $attributes = $event->getAttributes()->toArray();
            if (isset($attributes['exception.message']) && is_string($attributes['exception.message'])) {
                $attributes['exception.message'] = Redactor::text($attributes['exception.message']);
            }
            if (isset($attributes['exception.stacktrace']) && is_string($attributes['exception.stacktrace'])) {
                $attributes['exception.stacktrace'] = Redactor::stackTrace($attributes['exception.stacktrace']);
            }
            $events[] = new Event(
                $event->getName(),
                $event->getEpochNanos(),
                Attributes::create($attributes),
            );
        }
        return $events;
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
        return $this->span->getStatus();
    }

    public function getStartEpochNanos(): int {
        return $this->span->getStartEpochNanos();
    }

    /** @return AttributesInterface<string, mixed> */
    public function getAttributes(): AttributesInterface {
        return $this->span->getAttributes();
    }

    /** @return list<LinkInterface> */
    public function getLinks(): array {
        return $this->span->getLinks();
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
