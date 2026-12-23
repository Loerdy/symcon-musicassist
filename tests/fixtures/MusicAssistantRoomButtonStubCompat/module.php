<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../MusicAssistantRoomButton/module.php';

class MusicAssistantRoomButtonStubCompat extends MusicAssistantRoomButton
{
    // Gemeinsame Testuhr in Sekunden; null verwendet die echte Zeit.
    public static ?float $now = null;
    // Simuliert einen Player, dessen Schnittstelle beim Library-Update noch nicht verfügbar ist.
    public static bool $playerUnavailable = false;

    // Die Stubs führen Timer nicht aus; Tests prüfen das geplante Intervall und rufen die Zielaktion selbst auf.
    public function GetTimerIntervalForTest(string $Ident): int
    {
        return $this->GetTimerInterval($Ident);
    }

    public function GetMessageListForTest(): array
    {
        return $this->GetMessageList();
    }

    public function ReadAttributeForTest(string $Name)
    {
        return $Name === 'Mode' ? $this->ReadAttributeString($Name) : $this->ReadAttributeInteger($Name);
    }

    protected function now(): float
    {
        return self::$now ?? parent::now();
    }

    protected function playerMediaType(int $playerId)
    {
        if (self::$playerUnavailable) {
            throw new TypeError('MusicAssistantPlayer::GetMediaType(): Return value must be of type string, false returned');
        }
        return parent::playerMediaType($playerId);
    }
}
