<?php

namespace App\Console\Commands;

use App\WebSocket\NodeWorker;
use Illuminate\Console\Command;

class NodeWebSocketServer extends Command
{
    protected $signature = 'ws-server
        {action=start : start | stop | restart | reload | status}
        {--d : Start in daemon mode}
        {--host=0.0.0.0 : Listen address}
        {--port=8076 : Listen port}';

    protected $description = 'Start the WebSocket server for node-panel synchronization';

    public function handle(): int
    {
        $port = filter_var($this->option('port'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 65535],
        ]);
        if ($port === false) {
            $this->error('WebSocket port must be an integer between 1 and 65535.');
            return self::INVALID;
        }

        global $argv;
        $action = $this->argument('action');

        $argv[1] = $action;
        if ($this->option('d')) {
            $argv[2] = '-d';
        }

        $host = $this->option('host');
        $worker = new NodeWorker($host, $port);
        $worker->run();
        return self::SUCCESS;
    }
}
