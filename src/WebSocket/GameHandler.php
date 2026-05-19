<?php

namespace App\WebSocket;

use App\Service\GameService;
use Ratchet\ConnectionInterface;
use Ratchet\MessageComponentInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

class GameHandler implements MessageComponentInterface
{
    /** @var \SplObjectStorage<ConnectionInterface, array{roomCode: string, username: string}> */
    private \SplObjectStorage $clients;

    /** @var ConnectionInterface roomCode → connections */
    private array $rooms = [];

    /** @var array<string, array{timer: ?TimerInterface, timeLeft: int}> */
    private array $timers = [];

    private ?LoopInterface $loop = null;

    public function __construct(private readonly GameService $gameService) {
        $this->clients = new \SplObjectStorage();
    }

    public function setLoop(LoopInterface $loop): void
    {
        $this->loop = $loop;
    }

    // -------------------------------------------------------------------------
    // Ratchet lifecycle
    // -------------------------------------------------------------------------

    public function onOpen(ConnectionInterface $conn): void
    {
        $this->clients->attach($conn, ['roomCode' => null, 'username' => null]);
        echo "[CONNECT] #{$conn->resourceId}\n";
    }

    public function onClose(ConnectionInterface $conn): void
    {
        $meta = $this->clients[$conn];
        $roomCode = $meta['roomCode'];
        $username = $meta['username'];

        if ($roomCode && $username) {
            $this->removeFromRoom($conn, $roomCode, $username);
        }

        $this->clients->detach($conn);
        echo "[DISCONNECT] #{$conn->resourceId} ({$username})\n";
    }

    public function onError(ConnectionInterface $conn, \Exception $e): void
    {
        echo "[ERROR] #{$conn->resourceId}: {$e->getMessage()}\n";
        $conn->close();
    }

    public function onMessage(ConnectionInterface $from, $rawMsg): void
    {
        $data = json_decode($rawMsg, true);
        if (!is_array($data) || !isset($data['type'])) {
            $this->send($from, ['type' => 'error', 'message' => 'Invalid message format']);
            return;
        }

        echo "[MSG] #{$from->resourceId} → {$data['type']}\n";

        match ($data['type']) {
            'create_room'  => $this->handleCreateRoom($from, $data),
            'join_room'    => $this->handleJoinRoom($from, $data),
            'start_game'   => $this->handleStartGame($from, $data),
            'submit_word'  => $this->handleSubmitWord($from, $data),
            default        => $this->send($from, ['type' => 'error', 'message' => "Unknown type: {$data['type']}"]),
        };
    }

    // -------------------------------------------------------------------------
    // Handlers
    // -------------------------------------------------------------------------

    private function handleCreateRoom(ConnectionInterface $conn, array $data): void
    {
        $username = $this->sanitize($data['username'] ?? '');
        if (!$username) {
            $this->send($conn, ['type' => 'error', 'message' => 'Username required']);
            return;
        }

        do {
            $code = strtoupper(substr(md5(uniqid()), 0, 6));
        } while ($this->gameService->roomExists($code));

        $this->gameService->createRoom($code, $username);
        $this->rooms[$code] = [];

        $this->joinRoom($conn, $code, $username);

        $this->send($conn, [
            'type'     => 'room_created',
            'roomCode' => $code,
        ]);
    }

    private function handleJoinRoom(ConnectionInterface $conn, array $data): void
    {
        $code     = strtoupper($this->sanitize($data['roomCode'] ?? ''));
        $username = $this->sanitize($data['username'] ?? '');

        if (!$code || !$username) {
            $this->send($conn, ['type' => 'error', 'message' => 'roomCode and username required']);
            return;
        }

        if (!$this->gameService->roomExists($code)) {
            $this->send($conn, ['type' => 'error', 'message' => 'Room not found']);
            return;
        }

        if ($this->gameService->isInGame($code)) {
            $this->send($conn, ['type' => 'error', 'message' => 'Game already in progress']);
            return;
        }

        // Check username not already taken
        foreach ($this->gameService->getPlayers($code) as $p) {
            if ($p['username'] === $username) {
                $this->send($conn, ['type' => 'error', 'message' => 'Username already taken in this room']);
                return;
            }
        }

        $this->gameService->addPlayer($code, $username);
        $this->joinRoom($conn, $code, $username);

        // Tell everyone a new player joined
        $this->broadcastToRoom($code, [
            'type'    => 'player_joined',
            'username'=> $username,
            'players' => $this->gameService->getPlayers($code),
        ]);
    }

    private function handleStartGame(ConnectionInterface $conn, array $data): void
    {
        $meta = $this->clients[$conn];
        $code = $meta['roomCode'];

        if (!$code) {
            $this->send($conn, ['type' => 'error', 'message' => 'Not in a room']);
            return;
        }

        if ($this->gameService->getPlayerCount($code) < 2) {
            $this->send($conn, ['type' => 'error', 'message' => 'Need at least 2 players to start']);
            return;
        }

        $turnData = $this->gameService->startGame($code);

        $this->broadcastToRoom($code, [
            'type'    => 'game_started',
            'players' => $this->gameService->getPlayers($code),
        ]);

        $this->startTurn($code, $turnData);
    }

    private function handleSubmitWord(ConnectionInterface $conn, array $data): void
    {
        $meta     = $this->clients[$conn];
        $code     = $meta['roomCode'];
        $username = $meta['username'];
        $word     = $this->sanitize($data['word'] ?? '');

        if (!$code || !$username || !$word) {
            return;
        }

        $result = $this->gameService->submitWord($code, $username, $word);

        match ($result['outcome']) {
            'valid' => $this->handleValidWord($code, $result),
            default => $this->send($conn, [
                'type'    => 'word_rejected',
                'reason'  => $result['outcome'],
                'word'    => $word,
                'syllable'=> $result['syllable'] ?? null,
            ]),
        };
    }

    // -------------------------------------------------------------------------
    // Turn & timer management
    // -------------------------------------------------------------------------

    private function startTurn(string $code, array $turnData): void
    {
        $this->cancelTimer($code);

        $this->broadcastToRoom($code, [
            'type'          => 'turn_start',
            'currentPlayer' => $turnData['currentPlayer'],
            'syllable'      => $turnData['syllable'],
            'timeLeft'      => $turnData['timeLeft'],
        ]);

        if ($this->loop === null) {
            return;
        }

        $timeLeft = $turnData['timeLeft'];
        $this->timers[$code] = [
            'timeLeft' => $timeLeft,
            'timer'    => $this->loop->addPeriodicTimer(1.0, function () use ($code, &$timeLeft) {
                $timeLeft--;

                $this->broadcastToRoom($code, [
                    'type'     => 'timer_update',
                    'timeLeft' => $timeLeft,
                ]);

                if ($timeLeft <= 0) {
                    $this->cancelTimer($code);
                    $result = $this->gameService->handleTimeout($code);
                    $this->processTimeoutResult($code, $result);
                }
            }),
        ];
    }

    private function cancelTimer(string $code): void
    {
        if (isset($this->timers[$code]['timer']) && $this->loop) {
            $this->loop->cancelTimer($this->timers[$code]['timer']);
        }
        unset($this->timers[$code]);
    }

    private function handleValidWord(string $code, array $result): void
    {
        $this->cancelTimer($code);

        $this->broadcastToRoom($code, [
            'type'    => 'word_accepted',
            'word'    => $result['word'],
            'players' => $this->gameService->getPlayers($code),
        ]);

        $this->startTurn($code, $result);
    }

    private function processTimeoutResult(string $code, array $result): void
    {
        match ($result['outcome']) {
            'game_over' => $this->broadcastToRoom($code, [
                'type'    => 'game_over',
                'winner'  => $result['winner'],
                'loser'   => $result['loser'],
                'players' => $result['players'],
            ]),
            'eliminated' => (function () use ($code, $result) {
                $this->broadcastToRoom($code, [
                    'type'    => 'player_eliminated',
                    'player'  => $result['loser'],
                    'players' => $result['players'],
                ]);
                $this->startTurn($code, $result);
            })(),
            default => (function () use ($code, $result) {
                $this->broadcastToRoom($code, [
                    'type'    => 'player_lost_life',
                    'player'  => $result['player'],
                    'lives'   => $result['lives'],
                    'players' => $result['players'],
                ]);
                $this->startTurn($code, $result);
            })(),
        };
    }

    // -------------------------------------------------------------------------
    // Utilities
    // -------------------------------------------------------------------------

    private function joinRoom(ConnectionInterface $conn, string $code, string $username): void
    {
        $this->clients[$conn] = ['roomCode' => $code, 'username' => $username];
        $this->rooms[$code][] = $conn;

        $this->send($conn, [
            'type'     => 'room_joined',
            'roomCode' => $code,
            'username' => $username,
            'players'  => $this->gameService->getPlayers($code),
        ]);
    }

    private function removeFromRoom(ConnectionInterface $conn, string $code, string $username): void
    {
        if (isset($this->rooms[$code])) {
            $this->rooms[$code] = array_values(
                array_filter($this->rooms[$code], fn($c) => $c !== $conn)
            );

            if (empty($this->rooms[$code])) {
                unset($this->rooms[$code]);
                $this->cancelTimer($code);
            }
        }

        $this->gameService->removePlayer($code, $username);

        $this->broadcastToRoom($code, [
            'type'     => 'player_left',
            'username' => $username,
            'players'  => $this->gameService->getPlayers($code),
        ]);
    }

    private function broadcastToRoom(string $code, array $payload): void
    {
        foreach ($this->rooms[$code] ?? [] as $conn) {
            $this->send($conn, $payload);
        }
    }

    private function send(ConnectionInterface $conn, array $payload): void
    {
        $conn->send(json_encode($payload));
    }

    private function sanitize(string $value): string
    {
        return htmlspecialchars(trim($value), ENT_QUOTES, 'UTF-8');
    }
}
