<?php
declare(strict_types=1);

require_once __DIR__ . '/../libs/MusicAssistantSelectionOptions.php';

/**
 * Taster oder Fernbedienung eines Raums mit 2 bis 8 Tasten. Jede Taste spielt Musik (Übernahme vom Quell-Player oder
 * Playlist), Radio oder bedient den Raum-Player (Wiedergabe/Pause, Stopp, Lautstärke, Titelwechsel). Die Instanz merkt
 * sich, welche Taste die laufende Wiedergabe gestartet hat: Nur deren LED leuchtet, ihr nächster Druck stoppt bzw. gibt
 * übernommene Musik zurück, und jede andere Musik- oder Radiotaste ersetzt die Wiedergabe. Wurde die Wiedergabe
 * außerhalb gestartet, leuchten die LEDs aller Tasten ihrer Art (Musik oder Radio).
 */
class MusicAssistantRoomButton extends IPSModule
{
    use MusicAssistantSelectionOptions;

    private const PLAYER_MODULE_ID = '{70DC85BD-4828-B5F2-12E4-AC8B6A173B36}';
    // Werte der Player-Variable „Wiedergabe“ (Transport)
    private const TRANSPORT_PREVIOUS = 0;
    private const TRANSPORT_STOP = 1;
    private const TRANSPORT_PLAYING = 2;
    private const TRANSPORT_PAUSED = 3;
    private const TRANSPORT_NEXT = 4;
    private const MODE_NONE = '';
    private const MODE_TRANSFERRED = 'transferred';
    private const MODE_STARTED = 'started';
    private const MAX_BUTTONS = 8;
    private const BUTTON_COUNTS = [2, 4, 6, 8];
    private const ACTION_MUSIC = 0;
    private const ACTION_RADIO = 1;
    private const ACTION_PLAY_PAUSE = 2;
    private const ACTION_STOP = 3;
    private const ACTION_VOLUME_UP = 4;
    private const ACTION_VOLUME_DOWN = 5;
    private const ACTION_NEXT = 6;
    private const ACTION_PREVIOUS = 7;
    private const ACTION_CAPTIONS = [
        self::ACTION_MUSIC       => 'Music (playlist or take over)',
        self::ACTION_RADIO       => 'Radio',
        self::ACTION_PLAY_PAUSE  => 'Play/Pause',
        self::ACTION_STOP        => 'Stop',
        self::ACTION_VOLUME_UP   => 'Volume up',
        self::ACTION_VOLUME_DOWN => 'Volume down',
        self::ACTION_NEXT        => 'Next title',
        self::ACTION_PREVIOUS    => 'Previous title'
    ];
    // Eigenschaften einer Taste; der Property-Name ist „Button<Nummer><Feld>“.
    private const BUTTON_FIELDS = [
        'VariableID', 'Action', 'SourcePlayerID', 'Playlist', 'Radio',
        'LongPressVariableID', 'LongPressPlaylist', 'LongPressRadio', 'LedVariableID'
    ];
    // Eigenschaften der bisherigen Instanz mit nur einer Taste; Migrate() überträgt sie in Taste 1.
    private const LEGACY_FIELDS = [
        'ButtonVariableID'    => 'VariableID',
        'Content'             => 'Action',
        'SourcePlayerID'      => 'SourcePlayerID',
        'StartPlaylist'       => 'Playlist',
        'StartRadio'          => 'Radio',
        'LongPressVariableID' => 'LongPressVariableID',
        'LongPressPlaylist'   => 'LongPressPlaylist',
        'LongPressRadio'      => 'LongPressRadio',
        'LedVariableID'       => 'LedVariableID'
    ];
    // Medientyp laut Music Assistant (MediaType), den der Player über MASS_GetMediaType() meldet.
    private const MEDIA_TYPE_RADIO = 'radio';
    // Tastendruck und LED werden kurz verzögert über den Timer verarbeitet, damit MessageSink nicht auf HTTP wartet.
    private const PROCESS_DELAY = 100;
    // So lange nach einem Start gilt ein Stopp oder die noch laufende andere Art als Übergang, nicht als Ende.
    private const START_GRACE_SECONDS = 10;
    // Beim Library-Update lädt IP-Symcon die Player nacheinander neu; bis dahin wird die LED später erneut geschaltet.
    private const LED_RETRY_DELAY = 5000;
    private const LED_MAX_RETRIES = 3;
    private const ERROR_PLAYER_UNAVAILABLE = 1;
    private const SEMAPHORE_TIMEOUT = 15000;
    private const QUEUE_SEMAPHORE_TIMEOUT = 2000;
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
        $this->RegisterPropertyInteger('ButtonCount', 2);
        $this->RegisterPropertyBoolean('PauseCountsAsPlaying', false);
        for ($button = 1; $button <= self::MAX_BUTTONS; $button++) {
            foreach (self::BUTTON_FIELDS as $field) {
                $this->RegisterPropertyInteger($this->buttonProperty($button, $field), 0);
            }
        }

        // Wie die Wiedergabe begonnen wurde und durch welche Taste; bleibt über einen Neustart erhalten.
        $this->RegisterAttributeString('Mode', self::MODE_NONE);
        $this->RegisterAttributeInteger('ActiveButton', 0);

        $this->RegisterTimer('Process', 0, 'IPS_RequestAction($_IPS["TARGET"], "Process", 0);');
        $this->SetBuffer('PendingPresses', '[]');
        $this->SetBuffer('PendingLed', '0');
        $this->SetBuffer('StartedAt', '0');
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
    }

    /**
     * Überträgt die Einstellungen der früheren Instanz mit einer Taste in Taste 1. Werte, die nicht übertragen werden
     * können, bleiben unverändert erhalten.
     */
    public function Migrate($JSONData): string
    {
        parent::Migrate($JSONData);

        $data = json_decode((string)$JSONData);
        if (!is_object($data) || !is_object($data->configuration ?? null)) {
            return '';
        }
        $configuration = $data->configuration;
        $button1VariableId = $this->buttonProperty(1, 'VariableID');
        if (!property_exists($configuration, 'ButtonVariableID')
            || (property_exists($configuration, $button1VariableId) && $configuration->{$button1VariableId} !== 0)) {
            return '';
        }

        foreach (self::LEGACY_FIELDS as $legacy => $field) {
            if (property_exists($configuration, $legacy) && is_int($configuration->{$legacy})) {
                $configuration->{$this->buttonProperty(1, $field)} = $configuration->{$legacy};
                unset($configuration->{$legacy});
            }
        }
        if (is_object($data->attributes ?? null) && is_string($data->attributes->Mode ?? null)
            && $data->attributes->Mode !== self::MODE_NONE && (int)($data->attributes->ActiveButton ?? 0) === 0) {
            $data->attributes->ActiveButton = 1;
        }

        return (string)json_encode($data);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $status = $this->configurationStatus();
        $this->registerTriggers($status === IS_ACTIVE);
        $this->registerReferences();
        $this->SetStatus($status);
        if ($status === IS_ACTIVE && IPS_GetKernelRunlevel() === KR_READY) {
            $this->scheduleLed();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            if ($this->GetStatus() === IS_ACTIVE) {
                $this->scheduleLed();
            }
            return;
        }
        if ($Message !== VM_UPDATE || $this->GetStatus() !== IS_ACTIVE) {
            return;
        }
        foreach ($this->configuredButtons() as $button) {
            if ($SenderID === $this->readButton($button, 'VariableID')) {
                $this->schedulePress($button, false);
                return;
            }
            if ($this->hasLongPress($button) && $SenderID === $this->readButton($button, 'LongPressVariableID')) {
                $this->schedulePress($button, true);
                return;
            }
        }
        if (in_array($SenderID, $this->stateVariableIds($this->ReadPropertyInteger('RoomPlayerID')), true)) {
            $this->scheduleLed();
        }
    }

    public function GetConfigurationForm(): string
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $buttonCount = $this->buttonCount();
        $elements = [
            [
                'type'         => 'SelectInstance',
                'name'         => 'RoomPlayerID',
                'caption'      => 'Player of this room',
                'validModules' => [self::PLAYER_MODULE_ID],
                'onChange'     => 'IPS_RequestAction($id, "LoadPlaylists", $RoomPlayerID);'
            ],
            [
                'type'     => 'Select',
                'name'     => 'ButtonCount',
                'caption'  => 'Number of buttons',
                'options'  => array_map(static function (int $count): array {
                    return ['caption' => (string)$count, 'value' => $count];
                }, self::BUTTON_COUNTS),
                'onChange' => 'IPS_RequestAction($id, "ChangeButtonCount", $ButtonCount);'
            ],
            [
                'type'    => 'CheckBox',
                'name'    => 'PauseCountsAsPlaying',
                'caption' => 'Paused playback counts as playing'
            ]
        ];
        for ($button = 1; $button <= self::MAX_BUTTONS; $button++) {
            $elements[] = $this->buttonPanel($button, $roomPlayerId, $button <= $buttonCount);
        }
        $elements[] = [
            'type'    => 'Label',
            'caption' => 'Music: A press takes over the playback of the source player if it is playing, otherwise it starts the playlist. Radio: A press starts the station. A long press always starts the second playlist or station. The next press of the same button returns taken over playback to the source, or stops the playback; a press of another music or radio button replaces it. The LED of the button that started the playback is on while it plays; if the playback was started elsewhere, the LEDs of all buttons of its kind (music or radio) are on. The LED of other buttons is on while anything plays in this room.'
        ];

        $form = [
            'elements' => $elements,
            'actions'  => [
                [
                    'type'    => 'Select',
                    'name'    => 'TestButton',
                    'caption' => 'Button',
                    'options' => $this->testButtonOptions($buttonCount)
                ],
                [
                    'type'    => 'Button',
                    'caption' => 'Press button now',
                    'onClick' => 'MASS_PressButton($id, $TestButton);'
                ],
                [
                    'type'    => 'Button',
                    'caption' => 'Press long now',
                    'onClick' => 'MASS_PressButtonLong($id, $TestButton);'
                ]
            ],
            'status' => [
                ['code' => self::STATUS_INVALID_ROOM_PLAYER, 'icon' => 'error', 'caption' => 'The player of this room does not exist or is not a Music Assistant player.'],
                ['code' => self::STATUS_INVALID_SOURCE_PLAYER, 'icon' => 'error', 'caption' => 'The source player of a button does not exist or is not a Music Assistant player.'],
                ['code' => self::STATUS_SAME_PLAYER, 'icon' => 'error', 'caption' => 'The source player of a button must differ from the player of this room.'],
                ['code' => self::STATUS_FOREIGN_CONNECTION, 'icon' => 'error', 'caption' => 'The source players must be connected to the same Music Assistant Connection as the player of this room.'],
                ['code' => self::STATUS_INVALID_BUTTON, 'icon' => 'error', 'caption' => 'A button variable does not exist or is used for more than one button.'],
                ['code' => self::STATUS_INVALID_LED, 'icon' => 'error', 'caption' => 'An LED variable does not exist or is not a boolean variable.'],
                ['code' => self::STATUS_INVALID_LONG_PRESS, 'icon' => 'error', 'caption' => 'A long press variable does not exist or is used more than once.']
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
                for ($button = 1; $button <= self::MAX_BUTTONS; $button++) {
                    foreach (['Playlist' => 'Playlist', 'LongPressPlaylist' => 'Playlist', 'Radio' => 'Radio', 'LongPressRadio' => 'Radio'] as $field => $ident) {
                        $name = $this->buttonProperty($button, $field);
                        $this->UpdateFormField($name, 'options', json_encode(
                            $this->mediaOptions((int)$Value, $ident, $this->ReadPropertyInteger($name))
                        ));
                    }
                }
                break;

            case 'ChangeButtonCount':
                for ($button = 1; $button <= self::MAX_BUTTONS; $button++) {
                    $this->UpdateFormField('Button' . $button, 'visible', $button <= (int)$Value);
                }
                $this->UpdateFormField('TestButton', 'options', json_encode($this->testButtonOptions((int)$Value)));
                $this->UpdateFormField('TestButton', 'value', 1);
                break;

            case 'ChangeAction':
                $change = json_decode((string)$Value, true);
                if (!is_array($change) || count($change) !== 2) {
                    throw new Exception(sprintf($this->Translate('Unknown action: %s'), $Ident));
                }
                [$button, $action] = array_map('intval', $change);
                foreach ($this->fieldVisibility($action) as $field => $visible) {
                    $this->UpdateFormField($this->buttonProperty($button, $field), 'visible', $visible);
                }
                break;

            default:
                throw new Exception(sprintf($this->Translate('Unknown action: %s'), $Ident));
        }
    }

    public function PressButton(int $Button): void
    {
        $this->assertButtonUsable($Button);
        $this->withLock(function () use ($Button): void {
            $this->handlePress($Button);
        });
        $this->scheduleLed();
    }

    public function PressButtonLong(int $Button): void
    {
        $this->assertButtonUsable($Button);
        $this->withLock(function () use ($Button): void {
            $this->handleLongPress($Button);
        });
        $this->scheduleLed();
    }

    // Zeitquelle in Sekunden; in Tests ersetzbar.
    protected function now(): float
    {
        return microtime(true);
    }

    private function assertButtonUsable(int $button): void
    {
        if ($this->configurationStatus() !== IS_ACTIVE) {
            throw new Exception($this->Translate('The room button is not configured completely.'));
        }
        if (!in_array($button, $this->configuredButtons(), true)) {
            throw new Exception(sprintf($this->Translate('Button %d is not configured.'), $button));
        }
    }

    private function schedulePress(int $button, bool $long): void
    {
        try {
            $this->withQueueLock(function () use ($button, $long): void {
                $presses = $this->pendingPresses();
                // Mehrfache Aktualisierungen derselben Variable vor der Verarbeitung zählen als ein Druck.
                if (!in_array([$button, $long], $presses, true)) {
                    $presses[] = [$button, $long];
                    $this->SetBuffer('PendingPresses', json_encode($presses));
                }
            });
        } catch (Throwable $e) {
            $this->SendDebug(sprintf('Button %d failed', $button), $e->getMessage(), 0);
            $this->LogMessage(sprintf($this->Translate('Room button failed: %s'), $e->getMessage()), KL_ERROR);
            return;
        }
        $this->SetTimerInterval('Process', self::PROCESS_DELAY);
    }

    private function scheduleLed(): void
    {
        $this->SetBuffer('PendingLed', '1');
        $this->SetTimerInterval('Process', self::PROCESS_DELAY);
    }

    /**
     * @return array<int, array{0: int, 1: bool}>
     */
    private function pendingPresses(): array
    {
        $presses = json_decode($this->GetBuffer('PendingPresses'), true);
        if (!is_array($presses)) {
            return [];
        }
        return array_values(array_filter($presses, static function ($press): bool {
            return is_array($press) && is_int($press[0] ?? null) && is_bool($press[1] ?? null);
        }));
    }

    private function process(): void
    {
        $this->SetTimerInterval('Process', 0);
        $presses = [];
        $led = false;
        try {
            $this->withQueueLock(function () use (&$presses, &$led): void {
                $presses = $this->pendingPresses();
                $led = $this->GetBuffer('PendingLed') === '1';
                $this->SetBuffer('PendingPresses', '[]');
                $this->SetBuffer('PendingLed', '0');
            });
        } catch (Throwable $e) {
            // Die Aufträge bleiben in der Warteschlange und werden beim nächsten Lauf verarbeitet.
            $this->SendDebug('Process failed', $e->getMessage(), 0);
            $this->LogMessage(sprintf($this->Translate('Room button failed: %s'), $e->getMessage()), KL_ERROR);
            $this->SetTimerInterval('Process', self::PROCESS_DELAY);
            return;
        }
        if ($this->configurationStatus() !== IS_ACTIVE) {
            return;
        }

        foreach ($presses as [$button, $long]) {
            if (!in_array($button, $this->configuredButtons(), true)) {
                continue;
            }
            try {
                $this->withLock(function () use ($button, $long): void {
                    if ($long) {
                        $this->handleLongPress($button);
                    } else {
                        $this->handlePress($button);
                    }
                });
            } catch (Throwable $e) {
                $this->SendDebug(sprintf('Button %d failed', $button), $e->getMessage(), 0);
                $this->LogMessage(sprintf($this->Translate('Room button failed: %s'), $e->getMessage()), KL_ERROR);
            }
        }
        if ($led || $presses !== []) {
            try {
                $this->syncState();
                $this->SetBuffer('LedRetries', '0');
            } catch (Throwable $e) {
                if ($e->getCode() === self::ERROR_PLAYER_UNAVAILABLE && $this->retryLed()) {
                    $this->SendDebug('LED', $e->getMessage() . '; neuer Versuch folgt', 0);
                    return;
                }
                $this->SetBuffer('LedRetries', '0');
                $this->SendDebug('LED failed', $e->getMessage(), 0);
                $this->LogMessage(sprintf($this->Translate('Switching the LED failed: %s'), $e->getMessage()), KL_ERROR);
            }
        }
    }

    private function retryLed(): bool
    {
        $retries = (int)$this->GetBuffer('LedRetries');
        if ($retries >= self::LED_MAX_RETRIES) {
            return false;
        }
        $this->SetBuffer('LedRetries', (string)($retries + 1));
        $this->SetBuffer('PendingLed', '1');
        $this->SetTimerInterval('Process', self::LED_RETRY_DELAY);
        return true;
    }

    private function handlePress(int $button): void
    {
        $action = $this->readButton($button, 'Action');
        if ($action !== self::ACTION_MUSIC && $action !== self::ACTION_RADIO) {
            $this->handleControl($button, $action);
            return;
        }
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $tag = sprintf('Button %d', $button);

        if ($this->buttonOwnsPlayback($button)) {
            $sourcePlayerId = $action === self::ACTION_MUSIC ? $this->readButton($button, 'SourcePlayerID') : 0;
            // Übernommene Musik nur zurückgeben, wenn die Quelle inzwischen nichts anderes spielt.
            if ($this->ReadAttributeInteger('ActiveButton') === $button && $this->ReadAttributeString('Mode') === self::MODE_TRANSFERRED
                && $sourcePlayerId > 0 && !$this->isPlaying($sourcePlayerId)) {
                MASS_TransferPlayback($roomPlayerId, $sourcePlayerId);
                $this->SendDebug($tag, 'Wiedergabe an die Quelle zurückgegeben', 0);
            } else {
                // Der Player führt den Befehl aus und protokolliert Fehler selbst.
                IPS_RequestAction($roomPlayerId, 'Transport', self::TRANSPORT_STOP);
                $this->SendDebug($tag, 'Wiedergabe gestoppt', 0);
            }
            // Die Taste bleibt zugeordnet, bis der Raum steht; so flackern die LEDs bis dahin nicht.
            $this->WriteAttributeString('Mode', self::MODE_NONE);
            $this->SetBuffer('StartedAt', '0');
            return;
        }

        if ($action === self::ACTION_MUSIC) {
            $sourcePlayerId = $this->readButton($button, 'SourcePlayerID');
            if ($sourcePlayerId > 0 && $this->isPlaying($sourcePlayerId)) {
                MASS_TransferPlayback($sourcePlayerId, $roomPlayerId);
                $this->markStarted($button, self::MODE_TRANSFERRED);
                $this->SendDebug($tag, 'Wiedergabe von der Quelle übernommen', 0);
                return;
            }
            $this->startMedia($button, 'Playlist', $tag);
            return;
        }
        $this->startMedia($button, 'Radio', $tag);
    }

    // Startet immer die zweite Playlist bzw. den zweiten Sender und ersetzt, was im Raum läuft (auch übernommene Musik).
    private function handleLongPress(int $button): void
    {
        $action = $this->readButton($button, 'Action');
        if ($action !== self::ACTION_MUSIC && $action !== self::ACTION_RADIO) {
            $this->SendDebug(sprintf('Button %d long', $button), 'Bedientasten haben keinen langen Druck', 0);
            return;
        }
        $this->startMedia($button, $action === self::ACTION_RADIO ? 'LongPressRadio' : 'LongPressPlaylist', sprintf('Button %d long', $button));
    }

    private function handleControl(int $button, int $action): void
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        // Der Player führt die Befehle aus und protokolliert Fehler selbst.
        switch ($action) {
            case self::ACTION_PLAY_PAUSE:
                $playing = (int)GetValue($this->requireTransportVariable($roomPlayerId)) === self::TRANSPORT_PLAYING;
                IPS_RequestAction($roomPlayerId, 'Transport', $playing ? self::TRANSPORT_PAUSED : self::TRANSPORT_PLAYING);
                break;
            case self::ACTION_STOP:
                IPS_RequestAction($roomPlayerId, 'Transport', self::TRANSPORT_STOP);
                break;
            case self::ACTION_VOLUME_UP:
                IPS_RequestAction($roomPlayerId, 'VolumeUp', 1);
                break;
            case self::ACTION_VOLUME_DOWN:
                IPS_RequestAction($roomPlayerId, 'VolumeDown', 1);
                break;
            case self::ACTION_NEXT:
                IPS_RequestAction($roomPlayerId, 'Transport', self::TRANSPORT_NEXT);
                break;
            case self::ACTION_PREVIOUS:
                IPS_RequestAction($roomPlayerId, 'Transport', self::TRANSPORT_PREVIOUS);
                break;
            default:
                $this->SendDebug(sprintf('Button %d', $button), 'Unbekannte Aktion ' . $action, 0);
                return;
        }
        $this->SendDebug(sprintf('Button %d', $button), 'Aktion ' . $action . ' ausgeführt', 0);
    }

    private function startMedia(int $button, string $field, string $tag): void
    {
        $itemId = $this->readButton($button, $field);
        if ($itemId <= 0) {
            $this->SendDebug($tag, 'Keine Auswahl in ' . $field . '; nichts gestartet', 0);
            return;
        }
        $ident = $this->readButton($button, 'Action') === self::ACTION_RADIO ? 'Radio' : 'Playlist';
        // Der Player löst Playlist bzw. Sender selbst auf und protokolliert Fehler beim Start.
        IPS_RequestAction($this->ReadPropertyInteger('RoomPlayerID'), $ident, $itemId);
        $this->markStarted($button, self::MODE_STARTED);
        $this->SendDebug($tag, $ident . ' gestartet: ' . $itemId, 0);
    }

    private function markStarted(int $button, string $mode): void
    {
        $this->WriteAttributeInteger('ActiveButton', $button);
        $this->WriteAttributeString('Mode', $mode);
        $this->SetBuffer('StartedAt', (string)$this->now());
    }

    private function syncState(): void
    {
        $this->withLock(function (): void {
            $active = $this->activeButton();
            if ($active === 0) {
                if ($this->ReadAttributeInteger('ActiveButton') !== 0) {
                    $this->forgetActiveButton('Taste nicht mehr konfiguriert');
                }
                return;
            }
            $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
            $transport = (int)GetValue($this->requireTransportVariable($roomPlayerId));
            $idle = $transport !== self::TRANSPORT_PLAYING && $transport !== self::TRANSPORT_PAUSED;
            // Läuft eine andere Art (etwa Radio statt übernommener Musik), gibt es nichts mehr zurückzugeben.
            $otherKind = $transport === self::TRANSPORT_PLAYING && $this->roomPlaysRadio() !== $this->isRadioButton($active);
            if (!$idle && !$otherKind) {
                return;
            }
            $remaining = (float)$this->GetBuffer('StartedAt') + self::START_GRACE_SECONDS - $this->now();
            if ($remaining > 0) {
                // Übergang nach einem Start: später erneut prüfen, statt die Zuordnung sofort zu vergessen.
                $this->SetBuffer('PendingLed', '1');
                $this->SetTimerInterval('Process', (int)ceil($remaining * 1000));
                return;
            }
            $this->forgetActiveButton($idle ? 'Wiedergabe im Raum beendet' : 'Andere Art ersetzt die Wiedergabe');
        });
        $this->syncLeds();
    }

    private function forgetActiveButton(string $reason): void
    {
        $this->WriteAttributeInteger('ActiveButton', 0);
        $this->WriteAttributeString('Mode', self::MODE_NONE);
        $this->SetBuffer('StartedAt', '0');
        $this->SendDebug('State', $reason . '; Tastenzuordnung vergessen', 0);
    }

    private function syncLeds(): void
    {
        $roomPlays = $this->isPlaying($this->ReadPropertyInteger('RoomPlayerID'));
        $errors = [];
        foreach ($this->configuredButtons() as $button) {
            $ledId = $this->readButton($button, 'LedVariableID');
            if ($ledId <= 0) {
                continue;
            }
            $on = $this->isMediaButton($button) ? $this->buttonOwnsPlayback($button) : $roomPlays;
            // Nur bei Abweichung schalten, um unnötige Funkbefehle zu vermeiden. Eine fehlerhafte LED hält die übrigen nicht auf.
            try {
                if ((bool)GetValue($ledId) !== $on) {
                    RequestAction($ledId, $on);
                    $this->SendDebug(sprintf('LED %d', $button), $on ? 'an' : 'aus', 0);
                }
            } catch (Throwable $e) {
                $errors[] = sprintf('%d: %s', $button, $e->getMessage());
            }
        }
        if ($errors !== []) {
            throw new RuntimeException(implode('; ', $errors));
        }
    }

    /**
     * Gehört die laufende Wiedergabe im Raum zu dieser Musik- oder Radiotaste? Sie muss von ihrer Art sein und von ihr
     * gestartet worden sein; wurde sie außerhalb gestartet, gehört sie allen Tasten ihrer Art.
     */
    private function buttonOwnsPlayback(int $button): bool
    {
        if (!$this->isPlaying($this->ReadPropertyInteger('RoomPlayerID'))
            || $this->roomPlaysRadio() !== $this->isRadioButton($button)) {
            return false;
        }
        $active = $this->activeButton();
        return $active === 0 || $active === $button;
    }

    // Die zugeordnete Taste, sofern sie noch als Musik- oder Radiotaste konfiguriert ist; sonst 0.
    private function activeButton(): int
    {
        $active = $this->ReadAttributeInteger('ActiveButton');
        return in_array($active, $this->configuredButtons(), true) && $this->isMediaButton($active) ? $active : 0;
    }

    private function isMediaButton(int $button): bool
    {
        $action = $this->readButton($button, 'Action');
        return $action === self::ACTION_MUSIC || $action === self::ACTION_RADIO;
    }

    private function isRadioButton(int $button): bool
    {
        return $this->readButton($button, 'Action') === self::ACTION_RADIO;
    }

    private function hasLongPress(int $button): bool
    {
        return $this->isMediaButton($button) && $this->readButton($button, 'LongPressVariableID') > 0;
    }

    private function roomPlaysRadio(): bool
    {
        $playerId = $this->ReadPropertyInteger('RoomPlayerID');
        try {
            $mediaType = $this->playerMediaType($playerId);
        } catch (Throwable $e) {
            $mediaType = null;
        }
        // Ohne Medientyp wird nichts entschieden, damit keine Tastenzuordnung aufgrund einer fehlenden Antwort verloren geht.
        if (!is_string($mediaType)) {
            throw new RuntimeException(
                sprintf($this->Translate('The player #%d is not available.'), $playerId),
                self::ERROR_PLAYER_UNAVAILABLE
            );
        }
        return $mediaType === self::MEDIA_TYPE_RADIO;
    }

    // In Tests ersetzbar.
    protected function playerMediaType(int $playerId)
    {
        return @MASS_GetMediaType($playerId);
    }

    private function isPlaying(int $playerId): bool
    {
        $transport = (int)GetValue($this->requireTransportVariable($playerId));
        return $transport === self::TRANSPORT_PLAYING
            || ($transport === self::TRANSPORT_PAUSED && $this->ReadPropertyBoolean('PauseCountsAsPlaying'));
    }

    private function requireTransportVariable(int $playerId): int
    {
        $transportId = $this->transportVariableId($playerId);
        if ($transportId <= 0) {
            throw new UnexpectedValueException(sprintf($this->Translate('The player #%d has no playback variable.'), $playerId));
        }
        return $transportId;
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

    private function buttonProperty(int $button, string $field): string
    {
        return 'Button' . $button . $field;
    }

    private function readButton(int $button, string $field): int
    {
        return $this->ReadPropertyInteger($this->buttonProperty($button, $field));
    }

    private function buttonCount(): int
    {
        $count = $this->ReadPropertyInteger('ButtonCount');
        return in_array($count, self::BUTTON_COUNTS, true) ? $count : min(self::MAX_BUTTONS, max(1, $count));
    }

    /**
     * Tasten innerhalb der gewählten Anzahl, denen eine Taster-Variable zugewiesen ist. Einstellungen weiterer Tasten
     * bleiben gespeichert, werden aber nicht verwendet.
     *
     * @return int[]
     */
    private function configuredButtons(): array
    {
        $buttons = [];
        for ($button = 1; $button <= $this->buttonCount(); $button++) {
            if ($this->readButton($button, 'VariableID') > 0) {
                $buttons[] = $button;
            }
        }
        return $buttons;
    }

    private function configurationStatus(): int
    {
        $roomPlayerId = $this->ReadPropertyInteger('RoomPlayerID');
        $buttons = $this->configuredButtons();
        if ($roomPlayerId <= 0 || $buttons === []) {
            return IS_INACTIVE;
        }
        if (!$this->isMusicAssistantPlayer($roomPlayerId)) {
            return self::STATUS_INVALID_ROOM_PLAYER;
        }
        $triggers = [];
        foreach ($buttons as $button) {
            $status = $this->buttonStatus($button, $roomPlayerId, $triggers);
            if ($status !== IS_ACTIVE) {
                $this->SendDebug('Configuration', sprintf('Taste %d: Status %d', $button, $status), 0);
                return $status;
            }
        }
        return IS_ACTIVE;
    }

    /**
     * @param array<int, true> $triggers bereits verwendete Taster-Variablen; wird ergänzt
     */
    private function buttonStatus(int $button, int $roomPlayerId, array &$triggers): int
    {
        // Nur eine Musiktaste übernimmt; ein noch eingetragener Quell-Player anderer Tasten wird ignoriert.
        $sourcePlayerId = $this->readButton($button, 'Action') === self::ACTION_MUSIC ? $this->readButton($button, 'SourcePlayerID') : 0;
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
        $variableId = $this->readButton($button, 'VariableID');
        if (!IPS_VariableExists($variableId) || isset($triggers[$variableId])) {
            return self::STATUS_INVALID_BUTTON;
        }
        $triggers[$variableId] = true;
        $ledId = $this->readButton($button, 'LedVariableID');
        if ($ledId > 0
            && (!IPS_VariableExists($ledId) || (IPS_GetVariable($ledId)['VariableType'] ?? -1) !== VARIABLETYPE_BOOLEAN)) {
            return self::STATUS_INVALID_LED;
        }
        if ($this->hasLongPress($button)) {
            $longPressId = $this->readButton($button, 'LongPressVariableID');
            if (!IPS_VariableExists($longPressId) || isset($triggers[$longPressId])) {
                return self::STATUS_INVALID_LONG_PRESS;
            }
            $triggers[$longPressId] = true;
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
            foreach ($this->configuredButtons() as $button) {
                $wanted[$this->readButton($button, 'VariableID')] = true;
                if ($this->hasLongPress($button)) {
                    $wanted[$this->readButton($button, 'LongPressVariableID')] = true;
                }
            }
            // Auch ohne LED: die Tastenzuordnung endet, wenn der Raum steht oder eine andere Art die Wiedergabe ersetzt.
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
        $objectIds = [$this->ReadPropertyInteger('RoomPlayerID')];
        foreach ($this->configuredButtons() as $button) {
            foreach (['VariableID', 'SourcePlayerID', 'LedVariableID', 'LongPressVariableID'] as $field) {
                $objectIds[] = $this->readButton($button, $field);
            }
        }
        foreach (array_unique($objectIds) as $objectId) {
            if ($objectId > 0 && IPS_ObjectExists($objectId)) {
                $this->RegisterReference($objectId);
            }
        }
    }

    private function buttonPanel(int $button, int $roomPlayerId, bool $visible): array
    {
        $action = $this->readButton($button, 'Action');
        $visibility = $this->fieldVisibility($action);
        $field = function (string $name, array $element) use ($button, $visibility): array {
            $element['name'] = $this->buttonProperty($button, $name);
            if (isset($visibility[$name])) {
                $element['visible'] = $visibility[$name];
            }
            return $element;
        };
        $actionOptions = [];
        foreach (self::ACTION_CAPTIONS as $value => $caption) {
            $actionOptions[] = ['caption' => $caption, 'value' => $value];
        }
        $actionName = $this->buttonProperty($button, 'Action');

        return [
            'type'    => 'ExpansionPanel',
            'name'    => 'Button' . $button,
            'caption' => sprintf($this->Translate('Button %d'), $button) . $this->panelSummary($button),
            'visible' => $visible,
            'items'   => [
                $field('VariableID', [
                    'type'    => 'SelectVariable',
                    'caption' => 'Button (variable that is updated on each press)'
                ]),
                $field('Action', [
                    'type'     => 'Select',
                    'caption'  => 'Action',
                    'options'  => $actionOptions,
                    'onChange' => 'IPS_RequestAction($id, "ChangeAction", json_encode([' . $button . ', $' . $actionName . ']));'
                ]),
                $field('SourcePlayerID', [
                    'type'         => 'SelectInstance',
                    'caption'      => 'Take over playback from (optional)',
                    'validModules' => [self::PLAYER_MODULE_ID]
                ]),
                $field('Playlist', [
                    'type'    => 'Select',
                    'caption' => 'Playlist if nothing is taken over',
                    'options' => $this->mediaOptions($roomPlayerId, 'Playlist', $this->readButton($button, 'Playlist'))
                ]),
                $field('Radio', [
                    'type'    => 'Select',
                    'caption' => 'Station',
                    'options' => $this->mediaOptions($roomPlayerId, 'Radio', $this->readButton($button, 'Radio'))
                ]),
                $field('LongPressVariableID', [
                    'type'    => 'SelectVariable',
                    'caption' => 'Long press (optional)'
                ]),
                $field('LongPressPlaylist', [
                    'type'    => 'Select',
                    'caption' => 'Playlist for long press',
                    'options' => $this->mediaOptions($roomPlayerId, 'Playlist', $this->readButton($button, 'LongPressPlaylist'))
                ]),
                $field('LongPressRadio', [
                    'type'    => 'Select',
                    'caption' => 'Station for long press',
                    'options' => $this->mediaOptions($roomPlayerId, 'Radio', $this->readButton($button, 'LongPressRadio'))
                ]),
                $field('LedVariableID', [
                    'type'               => 'SelectVariable',
                    'caption'            => 'LED (optional)',
                    'validVariableTypes' => [VARIABLETYPE_BOOLEAN],
                    'requiredAction'     => 1
                ])
            ]
        ];
    }

    /**
     * Tasten zum Auslösen im Aktionsbereich, begrenzt auf die gewählte Anzahl.
     *
     * @return array<int, array{caption: string, value: int}>
     */
    private function testButtonOptions(int $count): array
    {
        $options = [];
        for ($button = 1; $button <= min(self::MAX_BUTTONS, max(1, $count)); $button++) {
            $options[] = ['caption' => sprintf($this->Translate('Button %d'), $button), 'value' => $button];
        }
        return $options;
    }

    // Kurzer Hinweis im Titel des Abschnitts, damit konfigurierte Tasten auch zugeklappt erkennbar sind.
    private function panelSummary(int $button): string
    {
        if ($this->readButton($button, 'VariableID') <= 0) {
            return '';
        }
        $caption = self::ACTION_CAPTIONS[$this->readButton($button, 'Action')] ?? null;
        return $caption === null ? '' : ': ' . $this->Translate($caption);
    }

    /**
     * Sichtbarkeit der von der Aktion abhängigen Felder einer Taste.
     *
     * @return array<string, bool>
     */
    private function fieldVisibility(int $action): array
    {
        $music = $action === self::ACTION_MUSIC;
        $radio = $action === self::ACTION_RADIO;
        return [
            'SourcePlayerID'      => $music,
            'Playlist'            => $music,
            'LongPressPlaylist'   => $music,
            'Radio'               => $radio,
            'LongPressRadio'      => $radio,
            'LongPressVariableID' => $music || $radio
        ];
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

    // Eigene kurze Sperre für die Warteschlange, damit MessageSink nicht hinter laufenden HTTP-Befehlen wartet.
    private function withQueueLock(callable $operation): void
    {
        $semaphore = 'MA_ROOM_BUTTON_QUEUE_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($semaphore, self::QUEUE_SEMAPHORE_TIMEOUT)) {
            throw new RuntimeException($this->Translate('The room button semaphore could not be acquired.'));
        }
        try {
            $operation();
        } finally {
            IPS_SemaphoreLeave($semaphore);
        }
    }
}
