<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../MusicAssistantRoomButton/module.php';

class MusicAssistantRoomButtonStubCompat extends MusicAssistantRoomButton
{
    // Die Stubs führen Timer nicht aus; Tests prüfen das geplante Intervall und rufen die Zielaktion selbst auf.
    public function GetTimerIntervalForTest(string $Ident): int
    {
        return $this->GetTimerInterval($Ident);
    }

    public function GetMessageListForTest(): array
    {
        return $this->GetMessageList();
    }
}
