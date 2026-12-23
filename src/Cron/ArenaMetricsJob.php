<?php

declare(strict_types=1);

namespace App\Cron;

use App\Agent\AgentStatusReader;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use App\Services\LaserLiga\Outbox\LaserLigaOutbox;
use App\Services\LaserLiga\Outbox\OutboxRepository;
use App\Services\ResultFileImportStateRepository;
use Lsr\Otel\InstrumentationRegistry;
use OpenTelemetry\API\Metrics\GaugeInterface;
use RuntimeException;
use Spiral\RoadRunner\Metrics\Metrics;
use Throwable;

/**
 * The state of the arena that is worth an alert, reported as OpenTelemetry gauges every minute: agents offline, result
 * files not imported, the LaserLiga outbox not drained and the TLS certificate running out. Does nothing while the
 * export is off. Attributes are bounded sets only: no ids, codes or names.
 */
final readonly class ArenaMetricsJob extends CronJob
{
    private const array IMPORT_STATES = ['queued', 'processing', 'failed'];

    private GaugeInterface $agents;
    private GaugeInterface $agentsOffline;
    private GaugeInterface $imports;
    private GaugeInterface $outboxPending;
    private GaugeInterface $outboxFailing;
    private GaugeInterface $outboxAge;
    private GaugeInterface $certificateExpiry;

    public function __construct(
        InstrumentationRegistry                 $instrumentation,
        private DeviceRegistry                  $devices,
        private AgentStatusReader               $agentStatus,
        private ResultFileImportStateRepository $importStates,
        private LaserLigaOutbox                 $outbox,
        private OutboxRepository                $outboxRepository,
        Metrics                                 $metrics,
        private bool                            $enabled = false,
        private string                         $certificate = '',
    ) {
        parent::__construct($metrics);
        $meter = $instrumentation->meter('esoul/laser-arena-control');
        $this->agents = $meter->createGauge('lac.agent.registered', '{agent}', 'Registered LaserMaxx PC agents.');
        $this->agentsOffline = $meter->createGauge(
            'lac.agent.offline',
            '{agent}',
            'Registered agents that did not report within twice the heartbeat.',
        );
        $this->imports = $meter->createGauge(
            'lac.import.pending',
            '{file}',
            'Result files changed in the last day that are queued, being imported or failed.',
        );
        $this->outboxPending = $meter->createGauge('lac.outbox.pending', '{record}', 'Records waiting for LaserLiga.');
        $this->outboxFailing = $meter->createGauge(
            'lac.outbox.failing',
            '{record}',
            'Waiting records whose delivery failed at least once.',
        );
        $this->outboxAge = $meter->createGauge(
            'lac.outbox.oldest.age',
            's',
            'How long the oldest waiting record has been waiting; 0 when none waits.',
        );
        $this->certificateExpiry = $meter->createGauge(
            'lac.certificate.expires_in',
            's',
            'Remaining validity of the TLS certificate of the arena; negative once expired.',
        );
    }

    protected function metricLabel(): string {
        return 'arena_metrics';
    }

    protected function execute(): void {
        if ( ! $this->enabled) {
            return;
        }

        // One part failing (Redis down, a certificate that cannot be read) does not hide the others
        $failure = null;
        foreach ([$this->agents(...), $this->imports(...), $this->outbox(...), $this->certificate(...)] as $measure) {
            try {
                $measure();
            } catch (Throwable $e) {
                $failure ??= $e;
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
    }

    private function agents(): void {
        $devices = $this->devices->list(DeviceType::AGENT);
        $offline = 0;
        foreach ($devices as $device) {
            if ( ! $this->agentStatus->forDevice($device)->isOnline()) {
                $offline++;
            }
        }
        $this->agents->record(count($devices));
        $this->agentsOffline->record($offline);
    }

    private function imports(): void {
        $counts = $this->importStates->countUnfinished();
        foreach (self::IMPORT_STATES as $state) {
            $this->imports->record($counts[$state] ?? 0, ['lac.import.state' => $state]);
        }
    }

    private function outbox(): void {
        if ( ! $this->outbox->isEnabled()) {
            return;
        }
        $status = $this->outboxRepository->status();
        $this->outboxPending->record($status->pending);
        $this->outboxFailing->record($status->failing);
        $this->outboxAge->record($status->oldest === null ? 0 : max(0, time() - $status->oldest->getTimestamp()));
    }

    private function certificate(): void {
        if ($this->certificate === '') {
            return;
        }
        $pem = is_readable($this->certificate) ? file_get_contents($this->certificate) : false;
        // The first certificate of a chain file is the server's own
        $certificate = $pem === false ? false : openssl_x509_parse($pem);
        if ($certificate === false) {
            throw new RuntimeException('The TLS certificate of LAC_TLS_CERT cannot be read.');
        }
        $this->certificateExpiry->record($certificate['validTo_time_t'] - time());
    }
}
