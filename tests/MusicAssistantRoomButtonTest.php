<?php

declare(strict_types=1);

include_once __DIR__ . '/MusicAssistantTestCase.php';

class MusicAssistantRoomButtonTest extends MusicAssistantTestCase
{
    private const ROOM_BUTTON_MODULE_ID = '{1157B89A-A0BB-DDE5-2B6D-01BC5765C24A}';
    private const PLAYLIST_PROFILE = 'MA.Playlists.roombutton';
    private const RADIO_PROFILE = 'MA.Radios.roombutton';
    private const CONNECTION_EVENT = '{3D0660F0-556B-7070-DA8E-CD7C6D19595C}';
    private const PLAYING = 2;
    private const PAUSED = 3;
    private const IDLE = 1;

    private int $connectionId;
    private int $bathId;
    private int $officeId;
    private int $buttonId;
    private int $longPressId;

    protected function setUp(): void
    {
        parent::setUp();
        IPS_CreateVariableProfile(self::PLAYLIST_PROFILE, VARIABLETYPE_INTEGER);
        IPS_SetVariableProfileAssociation(self::PLAYLIST_PROFILE, 4, '500 Tracks', '', -1);
        IPS_SetVariableProfileAssociation(self::PLAYLIST_PROFILE, 9, 'Chill', '', -1);
        IPS_CreateVariableProfile(self::RADIO_PROFILE, VARIABLETYPE_INTEGER);
        IPS_SetVariableProfileAssociation(self::RADIO_PROFILE, 7, 'Radio Bob', '', -1);
        IPS_SetVariableProfileAssociation(self::RADIO_PROFILE, 8, 'SWR3', '', -1);

        $this->connectionId = $this->createConnection();
        $this->authenticate($this->connectionId);
        $this->bathId = $this->createRoomPlayer('bath');
        $this->officeId = $this->createRoomPlayer('office');
        $this->buttonId = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $this->longPressId = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        MusicAssistantConnectionHttpStub::$responses['player_queues/get_active_queue'] = static function (array $args): array {
            $result = ['queue_id' => 'queue-' . $args['player_id']];
            return ['raw' => ['result' => $result], 'result' => $result, 'success' => true, 'http_code' => 200, 'body' => json_encode(['result' => $result])];
        };
        $this->clearHttpCalls();
    }

    // Konfiguration

    public function testRoomButtonWithoutPlayerOrButtonIsInactive(): void
    {
        $this->assertSame(104, $this->instanceStatus($this->createRoomButton(['RoomPlayerID' => $this->bathId])));
        $this->assertSame(104, $this->instanceStatus($this->createRoomButton(['ButtonVariableID' => $this->buttonId])));
    }

    public function testCompleteConfigurationIsActive(): void
    {
        $this->assertSame(102, $this->instanceStatus($this->createRoomButton($this->defaults())));
    }

    public function testInvalidConfigurationsAreReported(): void
    {
        $otherConnectionId = $this->createConnection('127.0.0.2');
        $foreignPlayerId = $this->createPlayer($otherConnectionId, 'garden');
        $numberId = IPS_CreateVariable(VARIABLETYPE_INTEGER);

        $this->assertSame(201, $this->instanceStatus($this->createRoomButton(['RoomPlayerID' => $this->connectionId] + $this->defaults())));
        $this->assertSame(202, $this->instanceStatus($this->createRoomButton(['SourcePlayerID' => $this->buttonId] + $this->defaults())));
        $this->assertSame(203, $this->instanceStatus($this->createRoomButton(['SourcePlayerID' => $this->bathId] + $this->defaults())));
        $this->assertSame(204, $this->instanceStatus($this->createRoomButton(['SourcePlayerID' => $foreignPlayerId] + $this->defaults())));
        $this->assertSame(205, $this->instanceStatus($this->createRoomButton(['ButtonVariableID' => 99999] + $this->defaults())));
        $this->assertSame(206, $this->instanceStatus($this->createRoomButton(['LedVariableID' => $numberId] + $this->defaults())));
        $this->assertSame(207, $this->instanceStatus($this->createRoomButton(['LongPressVariableID' => 99999] + $this->defaults())));
        $this->assertSame(207, $this->instanceStatus($this->createRoomButton(['LongPressVariableID' => $this->buttonId] + $this->defaults())));
    }

    public function testFormOffersPlaylistsOfRoomPlayer(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());

        $form = json_decode(IPS\InstanceManager::getInstanceInterface($roomButtonId)->GetConfigurationForm(), true);
        $expected = [['caption' => '-', 'value' => 0], ['caption' => '500 Tracks', 'value' => 4], ['caption' => 'Chill', 'value' => 9]];
        foreach (['StartPlaylist', 'LongPressPlaylist'] as $name) {
            $select = array_values(array_filter($form['elements'], static function (array $element) use ($name): bool {
                return ($element['name'] ?? '') === $name;
            }))[0];
            $this->assertSame($expected, $select['options'], $name);
        }
    }

    public function testButtonAndPlaybackOfRoomAreWatched(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['LedVariableID' => $ledId] + $this->defaults());

        $messages = $this->roomButton($roomButtonId)->GetMessageListForTest();

        $this->assertSame([VM_UPDATE], $messages[$this->buttonId]);
        $this->assertSame([VM_UPDATE], $messages[$this->transportId($this->bathId)]);
        $this->assertArrayNotHasKey($this->transportId($this->officeId), $messages);
        $this->assertArrayNotHasKey($this->longPressId, $messages);
    }

    public function testLongPressVariableIsWatchedWhenConfigured(): void
    {
        $roomButtonId = $this->createRoomButton($this->longPressDefaults());

        $this->assertSame([VM_UPDATE], $this->roomButton($roomButtonId)->GetMessageListForTest()[$this->longPressId]);
    }

    // Tastendruck

    public function testPressIsProcessedDelayedByTimer(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/play_media', null);

        $this->roomButton($roomButtonId)->MessageSink(1, $this->buttonId, VM_UPDATE, [true, false, false]);

        $this->assertSame([], $this->httpCalls());
        $this->assertSame(100, $this->roomButton($roomButtonId)->GetTimerIntervalForTest('Process'));

        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame('library://playlist/4', $this->lastCall('player_queues/play_media')['args']['media']);
        $this->assertSame(0, $this->roomButton($roomButtonId)->GetTimerIntervalForTest('Process'));
    }

    public function testPressWithoutPlaybackStartsPlaylistAndNextPressStops(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/play_media', null);

        MASS_PressButton($roomButtonId);
        $this->assertSame('library://playlist/4', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId);

        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testPressTakesOverPlaybackAndNextPressReturnsIt(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setTransport($this->officeId, self::PLAYING);

        MASS_PressButton($roomButtonId);
        $this->assertSame(
            ['source_queue_id' => 'queue-office', 'target_queue_id' => 'queue-bath'],
            $this->lastCall('player_queues/transfer')['args']
        );

        $this->setTransport($this->officeId, self::IDLE);
        $this->setTransport($this->bathId, self::PLAYING);
        MASS_PressButton($roomButtonId);

        $this->assertSame(
            ['source_queue_id' => 'queue-bath', 'target_queue_id' => 'queue-office'],
            $this->lastCall('player_queues/transfer')['args']
        );
    }

    public function testTakenOverPlaybackIsNotReturnedWhileSourcePlaysAgain(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setTransport($this->officeId, self::PLAYING);
        MASS_PressButton($roomButtonId);

        // Im Zimmer wurde inzwischen etwas Neues gestartet; das darf nicht überschrieben werden.
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId);

        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testPauseCountsAsPlayingOnlyWhenEnabled(): void
    {
        $this->simulateHttpResult('player_queues/play_media', null);
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setTransport($this->officeId, self::PAUSED);

        MASS_PressButton($this->createRoomButton($this->defaults()));
        $this->assertSame('library://playlist/4', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->clearHttpCalls();
        MASS_PressButton($this->createRoomButton(['PauseCountsAsPlaying' => true] + $this->defaults()));
        $this->assertSame('queue-office', $this->lastCall('player_queues/transfer')['args']['source_queue_id']);
    }

    public function testFailedTransferIsLoggedAndPlaylistIsNotStarted(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpFailure('player_queues/transfer');
        $this->setTransport($this->officeId, self::PLAYING);

        $this->roomButton($roomButtonId)->MessageSink(1, $this->buttonId, VM_UPDATE, [true, false, false]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([], array_values(array_filter($this->httpCalls(), static function (array $call): bool {
            return $call['command'] === 'player_queues/play_media';
        })));
        $this->assertStringContainsString(
            'Room button failed',
            json_encode(IPS\LogServer::getLogMessages((string)$roomButtonId))
        );
    }

    public function testInactiveRoomButtonIgnoresPress(): void
    {
        $roomButtonId = $this->createRoomButton(['ButtonVariableID' => 0] + $this->defaults());

        $this->roomButton($roomButtonId)->MessageSink(1, $this->buttonId, VM_UPDATE, [true, false, false]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([], $this->httpCalls());
        $this->expectException(Exception::class);
        MASS_PressButton($roomButtonId);
    }

    // Langer Druck

    public function testLongPressStartsSecondPlaylistDelayedByTimer(): void
    {
        $roomButtonId = $this->createRoomButton($this->longPressDefaults());
        $this->simulateHttpResult('player_queues/play_media', null);

        $this->roomButton($roomButtonId)->MessageSink(1, $this->longPressId, VM_UPDATE, [true, false, false]);
        $this->assertSame([], $this->httpCalls());

        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertCount(1, array_filter($this->httpCalls(), static function (array $call): bool {
            return $call['command'] === 'player_queues/play_media';
        }));
        $this->assertSame('library://playlist/9', $this->lastCall('player_queues/play_media')['args']['media']);
    }

    public function testLongPressReplacesTakenOverPlaybackAndNextPressOnlyStops(): void
    {
        $roomButtonId = $this->createRoomButton($this->longPressDefaults());
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->simulateHttpResult('player_queues/play_media', null);
        $this->setTransport($this->officeId, self::PLAYING);
        MASS_PressButton($roomButtonId);
        $this->setTransport($this->officeId, self::IDLE);
        $this->setTransport($this->bathId, self::PLAYING);

        $this->clearHttpCalls();
        MASS_PressButtonLong($roomButtonId);
        $this->assertSame('library://playlist/9', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId);
        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testLongPressWithoutPlaylistDoesNothing(): void
    {
        $roomButtonId = $this->createRoomButton(['LongPressVariableID' => $this->longPressId] + $this->defaults());

        MASS_PressButtonLong($roomButtonId);

        $this->assertSame([], $this->httpCalls());
    }

    // Radio

    public function testPlayerReportsMediaTypeOfCurrentItem(): void
    {
        $this->assertSame('', MASS_GetMediaType($this->bathId));

        $this->setMediaType($this->bathId, 'radio');
        $this->assertSame('radio', MASS_GetMediaType($this->bathId));

        $this->setMediaType($this->bathId, 'track');
        $this->assertSame('track', MASS_GetMediaType($this->bathId));

        $this->setMediaType($this->bathId, null);
        $this->assertSame('', MASS_GetMediaType($this->bathId));
    }

    public function testRadioButtonIgnoresSourcePlayer(): void
    {
        // Auch ein ungültiger, noch eingetragener Quell-Player stört einen Radiotaster nicht.
        $roomButtonId = $this->createRoomButton(['SourcePlayerID' => $this->bathId] + $this->radioDefaults());

        $this->assertSame(102, $this->instanceStatus($roomButtonId));
    }

    public function testFormShowsFieldsOfContent(): void
    {
        $radioForm = $this->formElements($this->createRoomButton($this->radioDefaults()));
        $musicForm = $this->formElements($this->createRoomButton($this->defaults()));

        $this->assertSame(
            [['caption' => '-', 'value' => 0], ['caption' => 'Radio Bob', 'value' => 7], ['caption' => 'SWR3', 'value' => 8]],
            $radioForm['StartRadio']['options']
        );
        foreach (['SourcePlayerID', 'StartPlaylist', 'LongPressPlaylist'] as $name) {
            $this->assertFalse($radioForm[$name]['visible'], $name);
            $this->assertTrue($musicForm[$name]['visible'], $name);
        }
        foreach (['StartRadio', 'LongPressRadio'] as $name) {
            $this->assertTrue($radioForm[$name]['visible'], $name);
            $this->assertFalse($musicForm[$name]['visible'], $name);
        }
    }

    public function testRadioPressStartsStationAndNextPressStops(): void
    {
        $roomButtonId = $this->createRoomButton($this->radioDefaults());
        $this->simulateHttpResult('player_queues/play_media', null);

        MASS_PressButton($roomButtonId);
        $this->assertSame('library://radio/7', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId);

        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testRadioPressReplacesMusicWithoutTakingOver(): void
    {
        $roomButtonId = $this->createRoomButton($this->radioDefaults());
        $this->simulateHttpResult('player_queues/play_media', null);
        $this->setMediaType($this->bathId, 'track');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->setTransport($this->officeId, self::PLAYING);
        $this->clearHttpCalls();

        MASS_PressButton($roomButtonId);

        $this->assertSame(['player_queues/get_active_queue', 'player_queues/play_media'], array_column($this->httpCalls(), 'command'));
        $this->assertSame('library://radio/7', $this->lastCall('player_queues/play_media')['args']['media']);
    }

    public function testRadioLongPressSwitchesToSecondStation(): void
    {
        $roomButtonId = $this->createRoomButton(['LongPressVariableID' => $this->longPressId, 'LongPressRadio' => 8] + $this->radioDefaults());
        $this->simulateHttpResult('player_queues/play_media', null);
        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();

        MASS_PressButtonLong($roomButtonId);

        $this->assertSame(['player_queues/get_active_queue', 'player_queues/play_media'], array_column($this->httpCalls(), 'command'));
        $this->assertSame('library://radio/8', $this->lastCall('player_queues/play_media')['args']['media']);
    }

    public function testMusicPressReplacesRadio(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->setTransport($this->officeId, self::PLAYING);
        $this->clearHttpCalls();

        MASS_PressButton($roomButtonId);

        $this->assertSame(['player_queues/get_active_queue', 'player_queues/get_active_queue', 'player_queues/transfer'], array_column($this->httpCalls(), 'command'));
        $this->assertSame('queue-office', $this->lastCall('player_queues/transfer')['args']['source_queue_id']);
    }

    public function testRadioReplacingTakenOverMusicPreventsReturn(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setTransport($this->officeId, self::PLAYING);
        MASS_PressButton($roomButtonId);
        $this->setTransport($this->officeId, self::IDLE);

        // Der Radiotaster ersetzt die übernommene Musik; der Musiktaster bemerkt das am Titel.
        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->roomButton($roomButtonId)->MessageSink(1, IPS_GetObjectIDByIdent('NowTitle', $this->bathId), VM_UPDATE, ['Title radio', true, '']);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        // Danach wird in der App wieder Musik gestartet: der Musiktaster stoppt sie, statt sie ins Zimmer zu schicken.
        $this->setMediaType($this->bathId, 'track');
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId);

        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testStateOfRoomIsWatchedWithoutLed(): void
    {
        $messages = $this->roomButton($this->createRoomButton($this->defaults()))->GetMessageListForTest();

        $this->assertSame([VM_UPDATE], $messages[$this->transportId($this->bathId)]);
        $this->assertSame([VM_UPDATE], $messages[IPS_GetObjectIDByIdent('NowTitle', $this->bathId)]);
    }

    public function testLedsShowOnlyTheirOwnContent(): void
    {
        $musicLedId = $this->createLed();
        $radioLedId = IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led2'));
        $musicButtonId = $this->createRoomButton(['LedVariableID' => $musicLedId] + $this->defaults());
        $radioButtonId = $this->createRoomButton(['ButtonVariableID' => $this->longPressId, 'LedVariableID' => $radioLedId] + $this->radioDefaults());

        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        IPS_RequestAction($musicButtonId, 'Process', 0);
        $this->roomButton($musicButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::PLAYING, true, self::IDLE]);
        IPS_RequestAction($musicButtonId, 'Process', 0);
        $this->roomButton($radioButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::PLAYING, true, self::IDLE]);
        IPS_RequestAction($radioButtonId, 'Process', 0);

        $this->assertSame([['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => true]]], $this->httpCalls());

        // Musik ersetzt das Radio: die Musik-LED geht an. Die Radio-LED geht aus.
        SetValue($radioLedId, true);
        $this->setMediaType($this->bathId, 'track');
        $this->clearHttpCalls();
        $this->roomButton($musicButtonId)->MessageSink(1, IPS_GetObjectIDByIdent('NowTitle', $this->bathId), VM_UPDATE, ['Title track', true, '']);
        IPS_RequestAction($musicButtonId, 'Process', 0);
        $this->roomButton($radioButtonId)->MessageSink(1, IPS_GetObjectIDByIdent('NowTitle', $this->bathId), VM_UPDATE, ['Title track', true, '']);
        IPS_RequestAction($radioButtonId, 'Process', 0);

        $this->assertSame([
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led', 'muted' => true]],
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => false]]
        ], $this->httpCalls());
    }

    // LED

    public function testLedFollowsPlaybackOfRoom(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['LedVariableID' => $ledId] + $this->defaults());
        IPS_RequestAction($roomButtonId, 'Process', 0);
        $this->clearHttpCalls();

        $this->setTransport($this->bathId, self::PLAYING);
        $this->roomButton($roomButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::PLAYING, true, self::IDLE]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        // Die LED-Variable gehört im Test einem weiteren Player (Mute); ihre Aktion sendet volume_mute.
        $this->assertSame('players/cmd/volume_mute', $this->httpCalls()[0]['command']);
        $this->assertTrue($this->httpCalls()[0]['args']['muted']);
    }

    public function testLedIsNotSwitchedWhenAlreadyCorrect(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['LedVariableID' => $ledId] + $this->defaults());

        $this->roomButton($roomButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::IDLE, false, self::IDLE]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([], $this->httpCalls());
    }

    // Hilfsfunktionen

    private function defaults(): array
    {
        return [
            'RoomPlayerID'     => $this->bathId,
            'ButtonVariableID' => $this->buttonId,
            'SourcePlayerID'   => $this->officeId,
            'StartPlaylist'    => 4
        ];
    }

    private function radioDefaults(): array
    {
        return [
            'RoomPlayerID'     => $this->bathId,
            'ButtonVariableID' => $this->buttonId,
            'Content'          => 1,
            'StartRadio'       => 7
        ];
    }

    private function setMediaType(int $playerInstanceId, ?string $mediaType): void
    {
        $playerId = IPS_GetProperty($playerInstanceId, 'PlayerID');
        $item = $mediaType === null
            ? null
            : ['queue_item_id' => 'item-' . $mediaType, 'media_item' => ['media_type' => $mediaType, 'name' => 'Title ' . $mediaType]];
        IPS\InstanceManager::getInstanceInterface($playerInstanceId)->ReceiveData(json_encode([
            'DataID'    => self::CONNECTION_EVENT,
            'Event'     => 'queue_updated',
            'ObjectID'  => 'queue-' . $playerId,
            'PlayerIDs' => [$playerId],
            'Data'      => ['current_item' => $item]
        ]));
    }

    private function formElements(int $instanceId): array
    {
        $form = json_decode(IPS\InstanceManager::getInstanceInterface($instanceId)->GetConfigurationForm(), true);
        $elements = [];
        foreach ($form['elements'] as $element) {
            if (isset($element['name'])) {
                $elements[$element['name']] = $element;
            }
        }
        return $elements;
    }

    private function longPressDefaults(): array
    {
        return ['LongPressVariableID' => $this->longPressId, 'LongPressPlaylist' => 9] + $this->defaults();
    }

    private function createRoomPlayer(string $playerId): int
    {
        $instanceId = IPS_CreateInstance(self::PLAYER_MODULE_ID);
        IPS_SetProperty($instanceId, 'PlayerID', $playerId);
        IPS_SetProperty($instanceId, 'PlaylistProfile', self::PLAYLIST_PROFILE);
        IPS_SetProperty($instanceId, 'RadioProfile', self::RADIO_PROFILE);
        IPS_SetProperty($instanceId, 'RadioMap', json_encode([
            '7' => 'library://radio/7',
            '8' => 'library://radio/8'
        ]));
        IPS_SetProperty($instanceId, 'PlaylistMap', json_encode([
            '4' => ['uri' => 'library://playlist/4', 'provider_mappings' => []],
            '9' => ['uri' => 'library://playlist/9', 'provider_mappings' => []]
        ]));
        IPS_ConnectInstance($instanceId, $this->connectionId);
        IPS_ApplyChanges($instanceId);

        return $instanceId;
    }

    // Als LED dient die Stumm-Variable eines weiteren Players: eine Boolean-Variable mit Aktion.
    private function createLed(): int
    {
        return IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led'));
    }

    private function createRoomButton(array $properties): int
    {
        $instanceId = IPS_CreateInstance(self::ROOM_BUTTON_MODULE_ID);
        foreach ($properties as $name => $value) {
            IPS_SetProperty($instanceId, $name, $value);
        }
        IPS_ApplyChanges($instanceId);
        $this->clearHttpCalls();

        return $instanceId;
    }

    private function roomButton(int $instanceId): MusicAssistantRoomButtonStubCompat
    {
        return IPS\InstanceManager::getInstanceInterface($instanceId);
    }

    private function instanceStatus(int $instanceId): int
    {
        return IPS_GetInstance($instanceId)['InstanceStatus'];
    }

    private function transportId(int $playerInstanceId): int
    {
        return IPS_GetObjectIDByIdent('Transport', $playerInstanceId);
    }

    private function setTransport(int $playerInstanceId, int $value): void
    {
        SetValue($this->transportId($playerInstanceId), $value);
    }

    private function lastCall(string $command): array
    {
        $calls = array_values(array_filter($this->httpCalls(), static function (array $call) use ($command): bool {
            return $call['command'] === $command;
        }));
        $this->assertNotEmpty($calls, 'Kein Aufruf von ' . $command);

        return $calls[count($calls) - 1];
    }
}
