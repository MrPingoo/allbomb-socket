<?php

namespace App\Service;

class GameService
{
    private const LIVES_PER_PLAYER = 3;
    private const TURN_DURATION    = 10;

    /** @var array<string, array<string, mixed>> */
    private array $rooms = [];

    public function __construct(private readonly DictionaryService $dictionary) {}

    // -------------------------------------------------------------------------
    // Room management
    // -------------------------------------------------------------------------

    public function createRoom(string $code, string $hostUsername): void
    {
        $this->rooms[$code] = [
            'code'          => $code,
            'status'        => 'waiting',
            'players'       => [],
            'order'         => [],
            'currentIndex'  => 0,
            'syllable'      => '',
            'usedWords'     => [],
            'timeLeft'      => self::TURN_DURATION,
        ];

        $this->addPlayer($code, $hostUsername, isHost: true);
    }

    public function roomExists(string $code): bool
    {
        return isset($this->rooms[$code]);
    }

    public function isInGame(string $code): bool
    {
        return ($this->rooms[$code]['status'] ?? '') === 'playing';
    }

    public function addPlayer(string $code, string $username, bool $isHost = false): void
    {
        $this->rooms[$code]['players'][$username] = [
            'username' => $username,
            'lives'    => self::LIVES_PER_PLAYER,
            'isHost'   => $isHost,
            'active'   => true,
        ];
    }

    public function removePlayer(string $code, string $username): void
    {
        if (!isset($this->rooms[$code])) {
            return;
        }

        unset($this->rooms[$code]['players'][$username]);

        $this->rooms[$code]['order'] = array_values(
            array_filter($this->rooms[$code]['order'], fn($u) => $u !== $username)
        );

        // Fix currentIndex if needed
        $count = count($this->rooms[$code]['order']);
        if ($count > 0) {
            $this->rooms[$code]['currentIndex'] %= $count;
        }
    }

    public function getPlayerCount(string $code): int
    {
        return count($this->rooms[$code]['players'] ?? []);
    }

    public function getRoomState(string $code): array
    {
        return $this->rooms[$code] ?? [];
    }

    public function getPlayers(string $code): array
    {
        return array_values($this->rooms[$code]['players'] ?? []);
    }

    // -------------------------------------------------------------------------
    // Game flow
    // -------------------------------------------------------------------------

    public function startGame(string $code): array
    {
        $room = &$this->rooms[$code];
        $room['status']       = 'playing';
        $room['usedWords']    = [];
        $room['currentIndex'] = 0;

        // Build turn order from active players
        $room['order'] = array_keys($room['players']);
        shuffle($room['order']);

        // Pick first syllable
        $room['syllable']  = $this->dictionary->getRandomSyllable();
        $room['timeLeft']  = self::TURN_DURATION;

        return $this->currentTurnData($code);
    }

    /**
     * A player submits a word. Returns result array with 'outcome' key:
     *  - 'valid'           → accepted, advance to next turn
     *  - 'invalid_word'    → not in dictionary
     *  - 'missing_syllable'→ syllable not found in word
     *  - 'already_used'    → word already played this game
     *  - 'wrong_turn'      → not this player's turn
     */
    public function submitWord(string $code, string $username, string $word): array
    {
        $room = &$this->rooms[$code];

        if ($room['status'] !== 'playing') {
            return ['outcome' => 'not_playing'];
        }

        $currentPlayer = $this->currentPlayer($code);
        if ($currentPlayer !== $username) {
            return ['outcome' => 'wrong_turn', 'currentPlayer' => $currentPlayer];
        }

        $word = mb_strtolower(trim($word));

        if (isset($room['usedWords'][$word])) {
            return ['outcome' => 'already_used', 'word' => $word];
        }

        if (!$this->dictionary->containsSyllable($word, $room['syllable'])) {
            return ['outcome' => 'missing_syllable', 'word' => $word, 'syllable' => $room['syllable']];
        }

        if (!$this->dictionary->isValid($word)) {
            return ['outcome' => 'invalid_word', 'word' => $word];
        }

        // Valid word!
        $room['usedWords'][$word] = true;
        $this->advanceTurn($code);

        $turnData = $this->currentTurnData($code);
        return array_merge(['outcome' => 'valid', 'word' => $word], $turnData);
    }

    /**
     * Timer expired for the current player: they lose a life.
     * Returns result with 'outcome':
     *  - 'lost_life'       → player lost a life, next turn
     *  - 'eliminated'      → player is out
     *  - 'game_over'       → only one player left
     */
    public function handleTimeout(string $code): array
    {
        $room    = &$this->rooms[$code];
        $current = $this->currentPlayer($code);

        $room['players'][$current]['lives']--;

        if ($room['players'][$current]['lives'] <= 0) {
            $room['players'][$current]['active'] = false;
            $room['order'] = array_values(
                array_filter($room['order'], fn($u) => $u !== $current)
            );

            $activePlayers = count($room['order']);

            if ($activePlayers <= 1) {
                $winner = $room['order'][0] ?? null;
                $room['status'] = 'finished';
                return [
                    'outcome'  => 'game_over',
                    'loser'    => $current,
                    'winner'   => $winner,
                    'players'  => $this->getPlayers($code),
                ];
            }

            // Keep currentIndex in bounds after removal
            $room['currentIndex'] %= $activePlayers;

            $turnData = $this->currentTurnData($code);
            return array_merge([
                'outcome'  => 'eliminated',
                'loser'    => $current,
                'players'  => $this->getPlayers($code),
            ], $turnData);
        }

        $this->advanceTurn($code);
        $turnData = $this->currentTurnData($code);
        return array_merge([
            'outcome'  => 'lost_life',
            'player'   => $current,
            'lives'    => $room['players'][$current]['lives'],
            'players'  => $this->getPlayers($code),
        ], $turnData);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function currentPlayer(string $code): string
    {
        $room = $this->rooms[$code];
        return $room['order'][$room['currentIndex']];
    }

    private function advanceTurn(string $code): void
    {
        $room = &$this->rooms[$code];
        $count = count($room['order']);
        $room['currentIndex'] = ($room['currentIndex'] + 1) % $count;
        $room['syllable']     = $this->dictionary->getRandomSyllable();
        $room['timeLeft']     = self::TURN_DURATION;
    }

    private function currentTurnData(string $code): array
    {
        $room = $this->rooms[$code];
        return [
            'currentPlayer' => $room['order'][$room['currentIndex']],
            'syllable'      => $room['syllable'],
            'timeLeft'      => $room['timeLeft'],
        ];
    }
}
