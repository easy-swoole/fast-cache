<?php

declare(strict_types=1);

namespace EasySwoole\FastCache\Server;

use EasySwoole\Process\Socket\AbstractUnixProcess;
use EasySwoole\Process\Socket\UnixProcessConfig;
use EasySwoole\FastCache\Protocol\Command;
use EasySwoole\FastCache\Protocol\PacketCodec;
use EasySwoole\FastCache\Protocol\PacketReader;
use EasySwoole\FastCache\Storage\HashStore;
use EasySwoole\FastCache\Storage\QueueStore;
use EasySwoole\FastCache\Storage\ValueStore;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Socket;

/** @internal */
final class CacheProcess extends AbstractUnixProcess
{
    private bool $isStop = false;
    private ValueStore $values;
    private QueueStore $queues;
    private CommandHandler $handler;
    /** @var array<int, Socket> */
    private array $connections = [];

    public function __construct(
        UnixProcessConfig $config,
        private float $timeout,
        private string $maxMemLimit,
    ) {
        parent::__construct($config);
        $this->values = new ValueStore();
        $this->queues = new QueueStore();
        $this->handler = new CommandHandler($this->values, new HashStore(), $this->queues);
    }

    protected function run(mixed $arg): void
    {
        if (ini_set('memory_limit', $this->maxMemLimit) === false) {
            throw new RuntimeException("Could not set FastCache memory_limit to {$this->maxMemLimit}");
        }

        $mask = umask(0077);
        try {
            parent::run($arg);
        } finally {
            umask($mask);
        }
    }

    protected function onListenReady(): void
    {
        if (Coroutine::create($this->runExpirationSweep(...)) === false) {
            throw new RuntimeException('Could not start FastCache expiration coroutine');
        }
    }

    protected function onShutDown(): void
    {
        $this->isStop = true;
        $ownsSocket = $this->getSocketServer() !== null;
        parent::onShutDown();
        $this->queues->closeAll();

        $connections = $this->connections;
        $this->connections = [];
        foreach ($connections as $connection) {
            $connection->close();
        }

        $socketPath = $this->getConfig()->getSocketFile();
        clearstatcache(true, $socketPath);
        if ($ownsSocket && !is_link($socketPath) && file_exists($socketPath)
            && filetype($socketPath) === 'socket'
        ) {
            unlink($socketPath);
        }
    }

    protected function onAccept(Socket $socket): void
    {
        if ($this->isStop) {
            $socket->close();
            return;
        }

        $connectionId = spl_object_id($socket);
        $this->connections[$connectionId] = $socket;
        try {
            $request = PacketReader::readRequest($socket, hrtime(true) / 1_000_000_000 + $this->timeout);
            if ($request === null || $this->isStop) {
                return;
            }

            $endLine = $request['endLine'];
            try {
                $message = PacketCodec::decode($request['body']);
                $message['endLine'] = $endLine;
                $command = Command::fromArray($message);
                $response = PacketCodec::encode([true, $this->handler->dispatch($command)]);
            } catch (\Throwable $exception) {
                $response = PacketCodec::encode([false, $exception->getMessage()]);
            }

            $sendTimeout = $endLine - hrtime(true) / 1_000_000_000;
            if (!$this->isStop && $sendTimeout > 0) {
                $socket->sendAll($response, $sendTimeout);
            }
        } finally {
            if (isset($this->connections[$connectionId])) {
                unset($this->connections[$connectionId]);
                $socket->close();
            }
        }
    }

    private function runExpirationSweep(): void
    {
        while (!$this->isStop) {
            $count = $this->values->purgeExpired(256);
            Coroutine::sleep($count === 256 ? 0.001 : 0.1);
        }
    }
}
