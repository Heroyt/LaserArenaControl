<?php

declare(strict_types=1);

namespace App\Cli\Commands\Agent;

use App\Devices\DeviceRegistry;
use App\Devices\DeviceRegistryException;
use App\Devices\DeviceType;
use App\Models\System;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AgentRegisterCommand extends Command
{
    public function __construct(private readonly DeviceRegistry $registry) {
        parent::__construct('agent:register');
    }

    public static function getDefaultName(): ?string {
        return 'agent:register';
    }

    public static function getDefaultDescription(): ?string {
        return 'Register the LaserMaxx PC agent of a system and print its token (shown once).';
    }

    protected function configure(): void {
        $this->addArgument('system', InputArgument::REQUIRED, 'Id or name of the system the agent serves.');
        $this->addArgument('name', InputArgument::OPTIONAL, 'Name of the agent (default: the system name).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $reference = $input->getArgument('system');
        $system = is_string($reference) ? $this->findSystem($reference) : null;
        if ($system === null) {
            $output->writeln('<error>Unknown system. Known: ' . implode(', ', $this->systemList()) . '</error>');
            return self::FAILURE;
        }
        $name = $input->getArgument('name');

        try {
            $issued = $this->registry->register(
                DeviceType::AGENT,
                is_string($name) && $name !== '' ? $name : $system->name,
                $system->id,
            );
        } catch (DeviceRegistryException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }

        $output->writeln(sprintf('Agent #%d registered for system "%s" (#%d).', $issued->device->id, $system->name, $system->id ?? 0));
        $output->writeln('Token (shown only now, put it in the agent configuration):');
        $output->writeln($issued->token);
        return self::SUCCESS;
    }

    private function findSystem(string $reference): ?System {
        $systems = System::getAll();
        // An exact id wins over a system that happens to be named like a number.
        foreach ($systems as $system) {
            if ((string) $system->id === $reference) {
                return $system;
            }
        }
        foreach ($systems as $system) {
            if (strcasecmp($system->name, $reference) === 0) {
                return $system;
            }
        }
        return null;
    }

    /**
     * @return list<string>
     */
    private function systemList(): array {
        $list = [];
        foreach (System::getAll() as $system) {
            $list[] = sprintf('%d (%s)', $system->id, $system->name);
        }
        return $list;
    }
}
