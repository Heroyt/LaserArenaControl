<?php

declare(strict_types=1);

namespace App\Cli\Commands\Agent;

use App\Devices\DeviceRegistry;
use App\Devices\DeviceRegistryException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class AgentRotateCommand extends Command
{
    public function __construct(private readonly DeviceRegistry $registry) {
        parent::__construct('agent:rotate');
    }

    public static function getDefaultName(): ?string {
        return 'agent:rotate';
    }

    public static function getDefaultDescription(): ?string {
        return 'Issue a new token for an agent; the old token stops working at once.';
    }

    protected function configure(): void {
        $this->addArgument('id', InputArgument::REQUIRED, 'Id of the agent (agent:list).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $id = $input->getArgument('id');
        if ( ! is_string($id) || ! ctype_digit($id)) {
            $output->writeln('<error>The id is a number.</error>');
            return self::INVALID;
        }
        try {
            $issued = $this->registry->rotate((int) $id);
        } catch (DeviceRegistryException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return self::FAILURE;
        }
        $output->writeln(sprintf('New token of agent #%d (shown only now):', $issued->device->id));
        $output->writeln($issued->token);
        return self::SUCCESS;
    }
}
