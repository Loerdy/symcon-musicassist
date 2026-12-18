<?php
declare(strict_types=1);

require_once __DIR__ . '/../libs/MusicAssistantSelectionOptions.php';

/**
 * Taster eines Raums: Ein Druck übernimmt die laufende Wiedergabe eines Quell-Players oder startet eine Playlist;
 * der nächste Druck gibt übernommene Musik zurück bzw. stoppt die selbst gestartete. Eine LED folgt der Wiedergabe.
 */
class MusicAssistantRoomButton extends IPSModule
{
    use MusicAssistantSelectionOptions;

    private const PLAYER_MODULE_ID = '{70DC85BD-4828-B5F2-12E4-AC8B6A173B36}';
    // Werte der Player-Variable „Wiedergabe“ (Transport)
    private const TRANSPORT_STOP = 1;
    private const TRANSPORT_PLAYING = 2;
    private const TRANSPORT_PAUSED = 3;
    private const MODE_NONE = '';
    private const MODE_TRANSFERRED = 'transferred';
    private const MODE_STARTED = 'started';
    // Tastendruck und LED werden kurz verzögert über den Timer verarbeitet, damit MessageSink nicht auf HTTP wartet.
    private const PROCESS_DELAY = 100;
    private const SEMAPHORE_TIMEOUT = 15000;
    private const STATUS_INVALID_ROOM_PLAYER = 201;
    private const STATUS_INVALID_SOURCE_PLAYER = 202;
    private const STATUS_SAME_PLAYER = 203;
    private const STATUS_FOREIGN_CONNECTION = 204;
    private const STATUS_INVALID_BUTTON = 205;
    private const STATUS_INVALID_LED = 206;
    private const STATUS_INVALID_LONG_PRESS = 207;

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyInteger('RoomPlayerID', 0);
        $this->RegisterPropertyInteger('ButtonVariableID', 0);
        $this->RegisterPropertyInteger('SourcePlayerID', 0);
        $this->RegisterPropertyInteger('StartPlaylist', 0);
        $this->RegisterPropertyInteger('LongPressVariableID', 0);
        $this->RegisterPropertyInteger('LongPressPlaylist', 0);
        $this->RegisterPropertyInteger('LedVariableID', 0);
        $this->RegisterPropertyBoolean('PauseCountsAsPlaying', false);

        // Wie die Wiedergabe begonnen wurde; bleibt über einen Neustart erhalten.
        $this->RegisterAttributeString('Mode', self::MODE_NONE);

        $this->RegisterTimer('Process', 0, 'IPS_RequestAction($_IPS["TARGET"], "Process", 0);');
        $this->SetBuffer('PendingPress', '0');
        $this->SetBuffer('PendingLongPress', '0');
        $this->SetBuffer('PendingLed', '0');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $status = $this->configurationStatus();
        $this->registerTriggers($status === IS_ACTIVE);
        $this->registerReferences();
        $this->SetStatus($status);
        if ($status === IS_ACTIVE && IPS_GetKernelRunlevel() === KR_READY) {
            $this->schedule('PendingLed');
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            if ($this->GetStatus() === IS_ACTIVE) {
                $this->schedule('PendingLed');
            }
            return;
        }
        if ($Message !== VM_UPDATE || $this->GetStatus() !== IS_ACTIVE) {
            return;
        }
        if ($SenderID === $this->ReadPropertyInteger('ButtonVariableID')) {
            $this->schedule('PendingPress');
        } elseif ($SenderID === $this->ReadPropertyInteger('LongPressVariableID')) {
            $this->schedule('PendingLongPress');
        } elseif ($SenderID === $this->transportVariableId($this->ReadPropertyInteger('RoomPlayerID'))) {
            $this->schedule('PendingLed');
        }
    }

    public function GetConfigurationForm(): string
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $form = [
            'elements' => [
                [
                    'type'         => 'SelectInstance',
                    'name'         => 'RoomPlayerID',
                    'caption'      => 'Player of this room',
                    'validModules' => [self::PLAYER_MODULE_ID],
                    'onChange'     => 'IPS_RequestAction($id, "LoadPlaylists", $RoomPlayerID);'
                ],
                [
                    'type'    => 'SelectVariable',
                    'name'    => 'ButtonVariableID',
                    'caption' => 'Button (variable that is updated on each press)'
                ],
                [
                    'type'         => 'SelectInstance',
                    'name'         => 'SourcePlayerID',
                    'caption'      => 'Take over playback from (optional)',
                    'validModules' => [self::PLAYER_MODULE_ID]
                ],
                [
                    'type'    => 'Select',
                    'name'    => 'StartPlaylist',
                    'caption' => 'Playlist if nothing is taken over',
                    'options' => $this->playlistOptions($roomPlayerId, $this->ReadPropertyInteger('StartPlaylist'))
                ],
                [
                    'type'    => 'SelectVariable',
                    'name'    => 'LongPressVariableID',
                    'caption' => 'Long press (optional)'
                ],
                [
                    'type'    => 'Select',
                    'name'    => 'LongPressPlaylist',
                    'caption' => 'Playlist for long press',
                    'options' => $this->playlistOptions($roomPlayerId, $this->ReadPropertyInteger('LongPressPlaylist'))
                ],
                [
                    'type'               => 'SelectVariable',
                    'name'               => 'LedVariableID',
                    'caption'            => 'LED (optional)',
                    'validVariableTypes' => [VARIABLETYPE_BOOLEAN],
                    'requiredAction'     => 1
                ],
                [
                    'type'    => 'CheckBox',
                    'name'    => 'PauseCountsAsPlaying',
                    'caption' => 'Paused playback counts as playing'
                ],
                [
                    'type'    => 'Label',
                    'caption' => 'A press takes over the playback of the source player if it is playing, otherwise it starts the playlist. The next press returns taken over playback to the source, or stops the playback. A long press always starts the playlist for long press in this room and replaces what is playing there. The LED is on while this room is playing.'
                ]
            ],
            'actions' => [
                [
                    'type'    => 'Button',
                    'caption' => 'Press button now',
                    'onClick' => 'MASS_PressButton($id);'
                ],
                [
                    'type'    => 'Button',
                    'caption' => 'Press long now',
                    'onClick' => 'MASS_PressButtonLong($id);'
                ]
            ],
            'status' => [
                ['code' => self::STATUS_INVALID_ROOM_PLAYER, 'icon' => 'error', 'caption' => 'The player of this room does not exist or is not a Music Assistant player.'],
                ['code' => self::STATUS_INVALID_SOURCE_PLAYER, 'icon' => 'error', 'caption' => 'The source player does not exist or is not a Music Assistant player.'],
                ['code' => self::STATUS_SAME_PLAYER, 'icon' => 'error', 'caption' => 'The source player must differ from the player of this room.'],
                ['code' => self::STATUS_FOREIGN_CONNECTION, 'icon' => 'error', 'caption' => 'Both players must be connected to the same Music Assistant Connection.'],
                ['code' => self::STATUS_INVALID_BUTTON, 'icon' => 'error', 'caption' => 'The button variable does not exist.'],
                ['code' => self::STATUS_INVALID_LED, 'icon' => 'error', 'caption' => 'The LED variable does not exist or is not a boolean variable.'],
                ['code' => self::STATUS_INVALID_LONG_PRESS, 'icon' => 'error', 'caption' => 'The long press variable does not exist or is the same as the button variable.']
            ]
        ];

        return json_encode($form);
    }

    public function RequestAction($Ident, $Value): void
    {
        switch ($Ident) {
            case 'Process':
                $this->process();
                break;

            case 'LoadPlaylists':
                $this->UpdateFormField('StartPlaylist', 'options', json_encode(
                    $this->playlistOptions((int)$Value, $this->ReadPropertyInteger('StartPlaylist'))
                ));
                $this->UpdateFormField('LongPressPlaylist', 'options', json_encode(
                    $this->playlistOptions((int)$Value, $this->ReadPropertyInteger('LongPressPlaylist'))
                ));
                break;

            default:
                throw new Exception(sprintf($this->Translate('Unknown action: %s'), $Ident));
        }
    }

    public function PressButton(): void
    {
        if ($this->configurationStatus() !== IS_ACTIVE) {
            throw new Exception($this->Translate('The room button is not configured completely.'));
        }
        $this->withLock(function (): void {
            $this->handlePress();
        });
    }

    public function PressButtonLong(): void
    {
        if ($this->configurationStatus() !== IS_ACTIVE) {
            throw new Exception($this->Translate('The room button is not configured completely.'));
        }
        $this->withLock(function (): void {
            $this->handleLongPress();
        });
    }

    private function schedule(string $buffer): void
    {
        $this->SetBuffer($buffer, '1');
        $this->SetTimerInterval('Process', self::PROCESS_DELAY);
    }

    private function process(): void
    {
        $this->SetTimerInterval('Process', 0);
        $press = $this->GetBuffer('PendingPress') === '1';
        $longPress = $this->GetBuffer('PendingLongPress') === '1';
        $led = $this->GetBuffer('PendingLed') === '1';
        $this->SetBuffer('PendingPress', '0');
        $this->SetBuffer('PendingLongPress', '0');
        $this->SetBuffer('PendingLed', '0');
        if ($this->configurationStatus() !== IS_ACTIVE) {
            return;
        }

        if ($press) {
            try {
                $this->withLock(function (): void {
                    $this->handlePress();
                });
            } catch (Throwable $e) {
                $this->SendDebug('Press failed', $e->getMessage(), 0);
                $this->LogMessage(sprintf($this->Translate('Room button failed: %s'), $e->getMessage()), KL_ERROR);
            }
        }
        if ($longPress) {
            try {
                $this->withLock(function (): void {
                    $this->handleLongPress();
                });
            } catch (Throwable $e) {
                $this->SendDebug('Long press failed', $e->getMessage(), 0);
                $this->LogMessage(sprintf($this->Translate('Room button failed: %s'), $e->getMessage()), KL_ERROR);
            }
        }
        if ($led) {
            try {
                $this->syncLed();
            } catch (Throwable $e) {
                $this->SendDebug('LED failed', $e->getMessage(), 0);
                $this->LogMessage(sprintf($this->Translate('Switching the LED failed: %s'), $e->getMessage()), KL_ERROR);
            }
        }
    }

    private function handlePress(): void
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $sourcePlayerId = $this->ReadPropertyInteger('SourcePlayerID');
        $mode = $this->ReadAttributeString('Mode');

        if ($this->isPlaying($roomPlayerId)) {
            // Übernommene Musik nur zurückgeben, wenn die Quelle inzwischen nichts anderes spielt.
            if ($mode === self::MODE_TRANSFERRED && $sourcePlayerId > 0 && !$this->isPlaying($sourcePlayerId)) {
                MASS_TransferPlayback($roomPlayerId, $sourcePlayerId);
                $this->SendDebug('Press', 'Wiedergabe an die Quelle zurückgegeben', 0);
            } else {
                // Der Player führt den Befehl aus und protokolliert Fehler selbst.
                IPS_RequestAction($roomPlayerId, 'Transport', self::TRANSPORT_STOP);
                $this->SendDebug('Press', 'Wiedergabe gestoppt', 0);
            }
            $this->WriteAttributeString('Mode', self::MODE_NONE);
            return;
        }

        if ($sourcePlayerId > 0 && $this->isPlaying($sourcePlayerId)) {
            MASS_TransferPlayback($sourcePlayerId, $roomPlayerId);
            $this->WriteAttributeString('Mode', self::MODE_TRANSFERRED);
            $this->SendDebug('Press', 'Wiedergabe von der Quelle übernommen', 0);
            return;
        }

        $playlist = $this->ReadPropertyInteger('StartPlaylist');
        if ($playlist <= 0) {
            $this->WriteAttributeString('Mode', self::MODE_NONE);
            $this->SendDebug('Press', 'Keine Playlist ausgewählt; nichts gestartet', 0);
            return;
        }
        // Der Player löst die Playlist selbst auf und protokolliert Fehler beim Start.
        IPS_RequestAction($roomPlayerId, 'Playlist', $playlist);
        $this->WriteAttributeString('Mode', self::MODE_STARTED);
        $this->SendDebug('Press', 'Playlist gestartet: ' . $playlist, 0);
    }

    // Startet immer die Playlist für den langen Druck und ersetzt, was im Raum läuft (auch übernommene Musik).
    private function handleLongPress(): void
    {
        $playlist = $this->ReadPropertyInteger('LongPressPlaylist');
        if ($playlist <= 0) {
            $this->SendDebug('Long press', 'Keine Playlist für den langen Druck ausgewählt; nichts gestartet', 0);
            return;
        }
        // Der Player löst die Playlist selbst auf und protokolliert Fehler beim Start.
        IPS_RequestAction($this->ReadPropertyInteger('RoomPlayerID'), 'Playlist', $playlist);
        $this->WriteAttributeString('Mode', self::MODE_STARTED);
        $this->SendDebug('Long press', 'Playlist gestartet: ' . $playlist, 0);
    }

    private function syncLed(): void
    {
        $ledId = $this->ReadPropertyInteger('LedVariableID');
        if ($ledId <= 0) {
            return;
        }
        $on = $this->isPlaying($this->ReadPropertyInteger('RoomPlayerID'));
        // Nur bei Abweichung schalten, um unnötige Funkbefehle zu vermeiden.
        if ((bool)GetValue($ledId) !== $on) {
            RequestAction($ledId, $on);
            $this->SendDebug('LED', $on ? 'an' : 'aus', 0);
        }
    }

    private function isPlaying(int $playerId): bool
    {
        $transportId = $this->transportVariableId($playerId);
        if ($transportId <= 0) {
            throw new UnexpectedValueException(sprintf($this->Translate('The player #%d has no playback variable.'), $playerId));
        }
        $transport = (int)GetValue($transportId);
        return $transport === self::TRANSPORT_PLAYING
            || ($transport === self::TRANSPORT_PAUSED && $this->ReadPropertyBoolean('PauseCountsAsPlaying'));
    }

    private function transportVariableId(int $playerId): int
    {
        if ($playerId <= 0 || !IPS_InstanceExists($playerId)) {
            return 0;
        }
        $variableId = @IPS_GetObjectIDByIdent('Transport', $playerId);
        return is_int($variableId) ? $variableId : 0;
    }

    private function configurationStatus(): int
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $buttonId = $this->ReadPropertyInteger('ButtonVariableID');
        if ($roomPlayerId <= 0 || $buttonId <= 0) {
            return IS_INACTIVE;
        }
        if (!$this->isMusicAssistantPlayer($roomPlayerId)) {
            return self::STATUS_INVALID_ROOM_PLAYER;
        }
        $sourcePlayerId = $this->ReadPropertyInteger('SourcePlayerID');
        if ($sourcePlayerId > 0) {
            if (!$this->isMusicAssistantPlayer($sourcePlayerId)) {
                return self::STATUS_INVALID_SOURCE_PLAYER;
            }
            if ($sourcePlayerId === $roomPlayerId) {
                return self::STATUS_SAME_PLAYER;
            }
            $roomConnectionId = (int)(IPS_GetInstance($roomPlayerId)['ConnectionID'] ?? 0);
            if ($roomConnectionId <= 0 || (int)(IPS_GetInstance($sourcePlayerId)['ConnectionID'] ?? 0) !== $roomConnectionId) {
                return self::STATUS_FOREIGN_CONNECTION;
            }
        }
        if (!IPS_VariableExists($buttonId)) {
            return self::STATUS_INVALID_BUTTON;
        }
        $ledId = $this->ReadPropertyInteger('LedVariableID');
        if ($ledId > 0
            && (!IPS_VariableExists($ledId) || (IPS_GetVariable($ledId)['VariableType'] ?? -1) !== VARIABLETYPE_BOOLEAN)) {
            return self::STATUS_INVALID_LED;
        }
        $longPressId = $this->ReadPropertyInteger('LongPressVariableID');
        if ($longPressId > 0 && (!IPS_VariableExists($longPressId) || $longPressId === $buttonId)) {
            return self::STATUS_INVALID_LONG_PRESS;
        }
        return IS_ACTIVE;
    }

    private function isMusicAssistantPlayer(int $instanceId): bool
    {
        return $instanceId > 0
            && IPS_InstanceExists($instanceId)
            && (IPS_GetInstance($instanceId)['ModuleInfo']['ModuleID'] ?? null) === self::PLAYER_MODULE_ID;
    }

    // Nur Objekt-IDs der Player-Variablen, keine Eigenschaften anderer Instanzen (beim Laden der Library nicht verfügbar).
    private function registerTriggers(bool $active): void
    {
        $wanted = [];
        if ($active) {
            $wanted[$this->ReadPropertyInteger('ButtonVariableID')] = true;
            if ($this->ReadPropertyInteger('LongPressVariableID') > 0) {
                $wanted[$this->ReadPropertyInteger('LongPressVariableID')] = true;
            }
            $transportId = $this->transportVariableId($this->ReadPropertyInteger('RoomPlayerID'));
            if ($this->ReadPropertyInteger('LedVariableID') > 0 && $transportId > 0) {
                $wanted[$transportId] = true;
            }
        }
        foreach ($this->GetMessageList() as $senderId => $messages) {
            if (in_array(VM_UPDATE, $messages, true) && !isset($wanted[$senderId])) {
                $this->UnregisterMessage($senderId, VM_UPDATE);
            }
        }
        foreach (array_keys($wanted) as $senderId) {
            $this->RegisterMessage($senderId, VM_UPDATE);
        }
    }

    private function registerReferences(): void
    {
        foreach ($this->GetReferenceList() as $referenceId) {
            $this->UnregisterReference($referenceId);
        }
        foreach (['RoomPlayerID', 'ButtonVariableID', 'SourcePlayerID', 'LedVariableID', 'LongPressVariableID'] as $property) {
            $objectId = $this->ReadPropertyInteger($property);
            if ($objectId > 0 && IPS_ObjectExists($objectId)) {
                $this->RegisterReference($objectId);
            }
        }
    }

    /**
     * Nur für das Formular: liest die Playlists aus dem Profil des gewählten Players.
     *
     * @return array<int, array{caption: string, value: int}>
     */
    private function playlistOptions(int $playerId, int $selected): array
    {
        $options = [['caption' => '-', 'value' => 0]];
        if ($this->isMusicAssistantPlayer($playerId)) {
            $variableId = @IPS_GetObjectIDByIdent('Playlist', $playerId);
            $playlists = $this->readSelectionOptionsOfVariable(
                is_int($variableId) ? $variableId : 0,
                (string)@IPS_GetProperty($playerId, 'PlaylistProfile')
            ) ?? [];
            foreach ($playlists as $playlist) {
                $options[] = ['caption' => $playlist['label'], 'value' => $playlist['value']];
            }
        }
        // Eine gespeicherte, nicht mehr angebotene Playlist bleibt sichtbar, statt still ersetzt zu werden.
        if ($selected > 0 && !in_array($selected, array_column($options, 'value'), true)) {
            $options[] = ['caption' => sprintf($this->Translate('Not available (%d)'), $selected), 'value' => $selected];
        }
        return $options;
    }

    private function withLock(callable $operation): void
    {
        $semaphore = 'MA_ROOM_BUTTON_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, self::SEMAPHORE_TIMEOUT)) {
            throw new RuntimeException($this->Translate('The room button semaphore could not be acquired.'));
        }
        try {
            $operation();
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }
}
