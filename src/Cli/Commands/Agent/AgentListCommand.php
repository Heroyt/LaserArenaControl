<?php

declare(strict_types=1);

namespace App\Cli\Commands\Agent;

use App\Agent\AgentStatusReader;
use App\Devices\DeviceRegistry;
use App\Devices\DeviceType;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class AgentListCommand extends Command
{
    public function __construct(
        private readonly DeviceRegistry   $registry,
        private readonly AgentStatusReader $status,
    ) {
        parent::__construct('agent:list');
    }

    public static function getDefaultName(): ?string {
        return 'agent:list';
    }

    public static function getDefaultDescription(): ?string {
        return 'List the registered LaserMaxx PC agents and their connection state.';
    }

    protected function configure(): void {
        $this->addOption('revoked', null, InputOption::VALUE_NONE, 'Include revoked agents.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $table = new Table($output);
        $table->setHeaders(['Id', 'Name', 'System', 'State', 'Last seen', 'Agent', 'Console']);
        foreach ($this->registry->list(DeviceType::AGENT, (bool) $input->getOption('revoked')) as $device) {
            $state = 'revoked';
            $agent = '-';
            $console = '-';
            $lastSeen = $device->lastSeenAt;
            if ( ! $device->isRevoked() && $device->systemId !== null) {
                $status = $this->status->forSystem($device->systemId);
                $state = $status->state;
                $agent = $status->connection->agent ?? '-';
                $console = $status->connection->state['console'] ?? '-';
                $lastSeen = $status->lastSeenAt;
            }
            $table->addRow([
                $device->id,
                $device->name,
                $device->systemId ?? '-',
                $state,
                $lastSeen?->format('Y-m-d H:i:s') ?? '-',
                $agent,
                $console,
            ]);
        }
        $table->render();
        return self::SUCCESS;
    }
}
