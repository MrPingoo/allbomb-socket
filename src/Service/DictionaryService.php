<?php

namespace App\Service;

class DictionaryService
{
    /** @var array<string, true> */
    private array $words = [];

    /** @var string[] */
    private array $syllables = [
        'AT', 'ON', 'AN', 'EN', 'OU', 'AI', 'AU', 'ER', 'ES',
        'IN', 'LE', 'LA', 'DE', 'RE', 'MA', 'PA', 'BO', 'ME',
        'FO', 'VE', 'OUR', 'EUR', 'ANT', 'ENT', 'OUR', 'AIN',
        'OIN', 'EAU', 'IEN', 'ION', 'QUE', 'CHE', 'TRE', 'BLE',
        'PLE', 'CLE', 'GNE', 'PHO', 'THE', 'SER', 'VER', 'MER',
        'TER', 'PER', 'BER', 'GER', 'LER', 'NER', 'SUR', 'LUR',
        'COM', 'CON', 'COR', 'COS', 'COT', 'PAR', 'PAL', 'PAN',
        'BAR', 'BAL', 'BAN', 'BAT', 'FAR', 'FAI', 'FAC', 'FAM',
        'GAR', 'GAL', 'GAZ', 'HAR', 'JAR', 'MAR', 'MAL', 'MAN',
        'NAT', 'NAV', 'OBJ', 'OBL', 'OCC', 'OCE', 'OCT', 'ODE',
    ];

    public function __construct(private readonly string $wordsFilePath)
    {
        $this->loadWords();
    }

    private function loadWords(): void
    {
        if (!file_exists($this->wordsFilePath)) {
            return;
        }

        $lines = file($this->wordsFilePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $word = mb_strtolower(trim($line));
            if (mb_strlen($word) >= 2) {
                $this->words[$word] = true;
            }
        }
    }

    public function isValid(string $word): bool
    {
        return isset($this->words[mb_strtolower(trim($word))]);
    }

    public function containsSyllable(string $word, string $syllable): bool
    {
        return str_contains(
            mb_strtolower($word),
            mb_strtolower($syllable)
        );
    }

    public function getRandomSyllable(): string
    {
        return $this->syllables[array_rand($this->syllables)];
    }

    public function getWordCount(): int
    {
        return count($this->words);
    }
}
