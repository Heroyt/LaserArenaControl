<?php

declare(strict_types=1);

namespace App\Core\Telemetry;

use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceDetectorInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;

/**
 * `service.instance.id` of the process: without it, parallel processes report the same metric series and the collector
 * keeps only one of them. An id of its own for every process would not do either, a RoadRunner worker lives for a few
 * requests. So the id is a numbered slot: `<host>:<mode>-<n>`, the lowest number no running process holds. There are
 * only as many series as there are processes at once, and a slot has one writer at a time.
 */
final class InstanceDetector implements ResourceDetectorInterface
{
    /** The name in OTEL_PHP_DETECTORS */
    public const string NAME = 'lac_instance';

    private ?string $id = null;

    /** @var resource|null The lock of the slot, held as long as the process runs */
    private $lock = null;

    /**
     * @param string $directory Where the lock files of the slots are; all processes of the application share it
     * @param string $mode      `http` or `jobs` for a RoadRunner worker, `cli` for the rest
     */
    public function __construct(private readonly string $directory, private readonly string $mode) {
    }

    public function __destruct() {
        if (is_resource($this->lock)) {
            fclose($this->lock);
        }
    }

    public function getResource(): ResourceInfo {
        return ResourceInfo::create(Attributes::create(['service.instance.id' => $this->id()]));
    }

    public function id(): string {
        return $this->id ??= php_uname('n') . ':' . $this->mode . '-' . $this->claim();
    }

    private function claim(): int|string {
        if (is_dir($this->directory) || @mkdir($this->directory, 0777, true) || is_dir($this->directory)) {
            for ($slot = 0; $slot < 256; $slot++) {
                // `e`: a command the process runs must not inherit the lock
                $file = @fopen($this->directory . $this->mode . '-' . $slot . '.lock', 'ce');
                if ($file === false) {
                    continue;
                }
                if (flock($file, LOCK_EX | LOCK_NB)) {
                    $this->lock = $file;
                    return $slot;
                }
                fclose($file);
            }
        }
        // No writable directory: a series of its own is better than a shared one
        return 'pid-' . getmypid();
    }
}
