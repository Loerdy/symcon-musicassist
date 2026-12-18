<?php
declare(strict_types=1);

require_once __DIR__ . '/../libs/MusicAssistantSelectionOptions.php';

/**
 * Taster eines Raums für Musik oder Radio. Musik: Ein Druck übernimmt die laufende Wiedergabe eines Quell-Players oder
 * startet eine Playlist; der nächste Druck gibt übernommene Musik zurück bzw. stoppt sie. Radio: Ein Druck startet einen
 * Sender, der nächste stoppt ihn. Läuft im Raum die jeweils andere Art, wird sie ersetzt. Eine LED zeigt, ob im Raum
 * die Art dieses Tasters läuft; so können sich Musik- und Radiotaster desselben Raums nicht gegenseitig stören.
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
    private const CONTENT_MUSIC = 0;
    private const CONTENT_RADIO = 1;
    // Medientyp laut Music Assistant (MediaType), den der Player über MASS_GetMediaType() meldet.
    private const MEDIA_TYPE_RADIO = 'radio';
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
        $this->RegisterPropertyInteger('Content', self::CONTENT_MUSIC);
        $this->RegisterPropertyInteger('ButtonVariableID', 0);
        $this->RegisterPropertyInteger('SourcePlayerID', 0);
        $this->RegisterPropertyInteger('StartPlaylist', 0);
        $this->RegisterPropertyInteger('LongPressVariableID', 0);
        $this->RegisterPropertyInteger('LongPressPlaylist', 0);
        $this->RegisterPropertyInteger('StartRadio', 0);
        $this->RegisterPropertyInteger('LongPressRadio', 0);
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
        } elseif (in_array($SenderID, $this->stateVariableIds($this->ReadPropertyInteger('RoomPlayerID')), true)) {
            $this->schedule('PendingLed');
        }
    }

    public function GetConfigurationForm(): string
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $music = $this->ReadPropertyInteger('Content') !== self::CONTENT_RADIO;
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
                    'type'     => 'Select',
                    'name'     => 'Content',
                    'caption'  => 'Button plays',
                    'options'  => [
                        ['caption' => 'Music (playlist or take over)', 'value' => self::CONTENT_MUSIC],
                        ['caption' => 'Radio', 'value' => self::CONTENT_RADIO]
                    ],
                    'onChange' => 'IPS_RequestAction($id, "ChangeContent", $Content);'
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
                    'validModules' => [self::PLAYER_MODULE_ID],
                    'visible'      => $music
                ],
                [
                    'type'    => 'Select',
                    'name'    => 'StartPlaylist',
                    'caption' => 'Playlist if nothing is taken over',
                    'options' => $this->mediaOptions($roomPlayerId, 'Playlist', $this->ReadPropertyInteger('StartPlaylist')),
                    'visible' => $music
                ],
                [
                    'type'    => 'Select',
                    'name'    => 'StartRadio',
                    'caption' => 'Station',
                    'options' => $this->mediaOptions($roomPlayerId, 'Radio', $this->ReadPropertyInteger('StartRadio')),
                    'visible' => !$music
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
                    'options' => $this->mediaOptions($roomPlayerId, 'Playlist', $this->ReadPropertyInteger('LongPressPlaylist')),
                    'visible' => $music
                ],
                [
                    'type'    => 'Select',
                    'name'    => 'LongPressRadio',
                    'caption' => 'Station for long press',
                    'options' => $this->mediaOptions($roomPlayerId, 'Radio', $this->ReadPropertyInteger('LongPressRadio')),
                    'visible' => !$music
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
                    'caption' => 'Music: A press takes over the playback of the source player if it is playing, otherwise it starts the playlist. The next press returns taken over playback to the source, or stops the playback. Radio: A press starts the station, the next press stops it. A long press always starts the second playlist or station. If the other kind is playing in this room (radio instead of music or vice versa), a press replaces it. The LED is on while this kind is playing in this room.'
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
                foreach (['StartPlaylist' => 'Playlist', 'LongPressPlaylist' => 'Playlist', 'StartRadio' => 'Radio', 'LongPressRadio' => 'Radio'] as $field => $ident) {
                    $this->UpdateFormField($field, 'options', json_encode(
                        $this->mediaOptions((int)$Value, $ident, $this->ReadPropertyInteger($field))
                    ));
                }
                break;

            case 'ChangeContent':
                $music = (int)$Value !== self::CONTENT_RADIO;
                foreach (['SourcePlayerID', 'StartPlaylist', 'LongPressPlaylist'] as $field) {
                    $this->UpdateFormField($field, 'visible', $music);
                }
                foreach (['StartRadio', 'LongPressRadio'] as $field) {
                    $this->UpdateFormField($field, 'visible', !$music);
                }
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
                $this->syncState();
            } catch (Throwable $e) {
                $this->SendDebug('LED failed', $e->getMessage(), 0);
                $this->LogMessage(sprintf($this->Translate('Switching the LED failed: %s'), $e->getMessage()), KL_ERROR);
            }
        }
    }

    private function handlePress(): void
    {
        if ($this->isRadioButton()) {
            $this->handleRadioPress();
            return;
        }
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $sourcePlayerId = $this->ReadPropertyInteger('SourcePlayerID');
        $mode = $this->ReadAttributeString('Mode');

        // Läuft Radio, zählt das hier nicht als Musik: der Druck ersetzt es wie bei Stille.
        if ($this->ownContentPlays()) {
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

    private function handleRadioPress(): void
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        if ($this->ownContentPlays()) {
            IPS_RequestAction($roomPlayerId, 'Transport', self::TRANSPORT_STOP);
            $this->WriteAttributeString('Mode', self::MODE_NONE);
            $this->SendDebug('Press', 'Radio gestoppt', 0);
            return;
        }
        $this->startMedia('Press', 'StartRadio');
    }

    // Startet immer die zweite Playlist bzw. den zweiten Sender und ersetzt, was im Raum läuft (auch übernommene Musik).
    private function handleLongPress(): void
    {
        $this->startMedia('Long press', $this->isRadioButton() ? 'LongPressRadio' : 'LongPressPlaylist');
    }

    private function startMedia(string $debugTag, string $property): void
    {
        $itemId = $this->ReadPropertyInteger($property);
        if ($itemId <= 0) {
            $this->SendDebug($debugTag, 'Keine Auswahl in ' . $property . '; nichts gestartet', 0);
            return;
        }
        $ident = $this->isRadioButton() ? 'Radio' : 'Playlist';
        // Der Player löst Playlist bzw. Sender selbst auf und protokolliert Fehler beim Start.
        IPS_RequestAction($this->ReadPropertyInteger('RoomPlayerID'), $ident, $itemId);
        $this->WriteAttributeString('Mode', self::MODE_STARTED);
        $this->SendDebug($debugTag, $ident . ' gestartet: ' . $itemId, 0);
    }

    private function syncState(): void
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        // Hat Radio die Musik ersetzt, gibt es nichts mehr an die Quelle zurückzugeben.
        if (!$this->isRadioButton() && $this->ReadAttributeString('Mode') !== self::MODE_NONE
            && $this->isPlaying($roomPlayerId) && $this->roomPlaysRadio()) {
            $this->WriteAttributeString('Mode', self::MODE_NONE);
            $this->SendDebug('State', 'Radio ersetzt die Musik; Übernahme vergessen', 0);
        }
        $this->syncLed();
    }

    private function syncLed(): void
    {
        $ledId = $this->ReadPropertyInteger('LedVariableID');
        if ($ledId <= 0) {
            return;
        }
        $on = $this->ownContentPlays();
        // Nur bei Abweichung schalten, um unnötige Funkbefehle zu vermeiden.
        if ((bool)GetValue($ledId) !== $on) {
            RequestAction($ledId, $on);
            $this->SendDebug('LED', $on ? 'an' : 'aus', 0);
        }
    }

    private function isRadioButton(): bool
    {
        return $this->ReadPropertyInteger('Content') === self::CONTENT_RADIO;
    }

    // Läuft im Raum die Art dieses Tasters? Alles außer Radio gilt als Musik.
    private function ownContentPlays(): bool
    {
        return $this->isPlaying($this->ReadPropertyInteger('RoomPlayerID'))
            && $this->roomPlaysRadio() === $this->isRadioButton();
    }

    private function roomPlaysRadio(): bool
    {
        return MASS_GetMediaType($this->ReadPropertyInteger('RoomPlayerID')) === self::MEDIA_TYPE_RADIO;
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

    /**
     * Variablen des Raum-Players, deren Aktualisierung LED und Zustand neu bewertet: Wiedergabe und Titel
     * (der Titel ändert sich auch, wenn Radio Musik ersetzt, ohne dass die Wiedergabe anhält).
     *
     * @return int[]
     */
    private function stateVariableIds(int $playerId): array
    {
        $ids = [];
        foreach (['Transport', 'NowTitle'] as $ident) {
            $variableId = $playerId > 0 && IPS_InstanceExists($playerId) ? @IPS_GetObjectIDByIdent($ident, $playerId) : false;
            if (is_int($variableId) && $variableId > 0) {
                $ids[] = $variableId;
            }
        }
        return $ids;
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
        // Ein Radiotaster übernimmt nichts; ein noch eingetragener Quell-Player wird ignoriert.
        $sourcePlayerId = $this->isRadioButton() ? 0 : $this->ReadPropertyInteger('SourcePlayerID');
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
            // Auch ohne LED: ein Musiktaster muss erkennen, wenn Radio übernommene Musik ersetzt.
            foreach ($this->stateVariableIds($this->ReadPropertyInteger('RoomPlayerID')) as $variableId) {
                $wanted[$variableId] = true;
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
     * Nur für das Formular: liest die Playlists bzw. Sender ($ident „Playlist“ oder „Radio“) aus dem Profil des
     * gewählten Players.
     *
     * @return array<int, array{caption: string, value: int}>
     */
    private function mediaOptions(int $playerId, string $ident, int $selected): array
    {
        $options = [['caption' => '-', 'value' => 0]];
        if ($this->isMusicAssistantPlayer($playerId)) {
            $variableId = @IPS_GetObjectIDByIdent($ident, $playerId);
            $items = $this->readSelectionOptionsOfVariable(
                is_int($variableId) ? $variableId : 0,
                (string)@IPS_GetProperty($playerId, $ident . 'Profile')
            ) ?? [];
            foreach ($items as $item) {
                $options[] = ['caption' => $item['label'], 'value' => $item['value']];
            }
        }
        // Eine gespeicherte, nicht mehr angebotene Auswahl bleibt sichtbar, statt still ersetzt zu werden.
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
