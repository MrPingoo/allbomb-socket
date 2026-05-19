<?php

namespace App\Command;

use App\WebSocket\GameHandler;
use Ratchet\Http\HttpServer;
use Ratchet\Server\IoServer;
use Ratchet\WebSocket\WsServer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:websocket-server',
    description: 'Start the AltBomb WebSocket server',
)]
class WebsocketServerCommand extends Command
{
    public function __construct(private readonly GameHandler $gameHandler)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('port', 'p', InputOption::VALUE_OPTIONAL, 'Port to listen on', $_ENV['WS_PORT'] ?? 8080)
            ->addOption('host', null, InputOption::VALUE_OPTIONAL, 'Host to listen on', $_ENV['WS_HOST'] ?? '0.0.0.0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $port = (int) $input->getOption('port');
        $host = $input->getOption('host');

        $output->writeln(sprintf(
            '<info>AltBomb WebSocket server started on %s:%d</info>',
            $host,
            $port
        ));
        $output->writeln('<comment>Press Ctrl+C to stop.</comment>');

        $server = IoServer::factory(
            new HttpServer(new WsServer($this->gameHandler)),
            $port,
            $host,
        );

        $this->gameHandler->setLoop($server->loop);

        $server->run();

        return Command::SUCCESS;
    }
}
