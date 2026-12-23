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
    private const ACTION_RADIO = 1;
    private const ACTION_PLAY_PAUSE = 2;
    private const ACTION_VOLUME_UP = 4;
    private const ACTION_NEXT = 6;
    private const START_GRACE_SECONDS = 10;

    private int $connectionId;
    private int $bathId;
    private int $officeId;
    private int $buttonId;
    private int $longPressId;
    private int $secondButtonId;

    protected function setUp(): void
    {
        parent::setUp();
        MusicAssistantRoomButtonStubCompat::$now = 1000.0;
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
        $this->secondButtonId = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        MusicAssistantConnectionHttpStub::$responses['player_queues/get_active_queue'] = static function (array $args): array {
            $result = ['queue_id' => 'queue-' . $args['player_id']];
            return ['raw' => ['result' => $result], 'result' => $result, 'success' => true, 'http_code' => 200, 'body' => json_encode(['result' => $result])];
        };
        $this->clearHttpCalls();
    }

    protected function tearDown(): void
    {
        MusicAssistantRoomButtonStubCompat::$now = null;
        MusicAssistantRoomButtonStubCompat::$playerUnavailable = false;
        parent::tearDown();
    }

    // Konfiguration

    public function testRoomButtonWithoutPlayerOrButtonIsInactive(): void
    {
        $this->assertSame(104, $this->instanceStatus($this->createRoomButton(['RoomPlayerID' => $this->bathId])));
        $this->assertSame(104, $this->instanceStatus($this->createRoomButton(['Button1VariableID' => $this->buttonId])));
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
        $this->assertSame(202, $this->instanceStatus($this->createRoomButton(['Button1SourcePlayerID' => $this->buttonId] + $this->defaults())));
        $this->assertSame(203, $this->instanceStatus($this->createRoomButton(['Button1SourcePlayerID' => $this->bathId] + $this->defaults())));
        $this->assertSame(204, $this->instanceStatus($this->createRoomButton(['Button1SourcePlayerID' => $foreignPlayerId] + $this->defaults())));
        $this->assertSame(205, $this->instanceStatus($this->createRoomButton(['Button1VariableID' => 99999] + $this->defaults())));
        $this->assertSame(206, $this->instanceStatus($this->createRoomButton(['Button1LedVariableID' => $numberId] + $this->defaults())));
        $this->assertSame(207, $this->instanceStatus($this->createRoomButton(['Button1LongPressVariableID' => 99999] + $this->defaults())));
        $this->assertSame(207, $this->instanceStatus($this->createRoomButton(['Button1LongPressVariableID' => $this->buttonId] + $this->defaults())));
    }

    public function testVariablesMustBeUniqueAcrossButtons(): void
    {
        $this->assertSame(205, $this->instanceStatus($this->createRoomButton(['Button2VariableID' => $this->buttonId] + $this->defaults())));
        $this->assertSame(207, $this->instanceStatus($this->createRoomButton([
            'Button2VariableID'          => $this->secondButtonId,
            'Button2LongPressVariableID' => $this->buttonId
        ] + $this->defaults())));
    }

    public function testErrorsOfSecondButtonAreReported(): void
    {
        $this->assertSame(205, $this->instanceStatus($this->createRoomButton(['Button2VariableID' => 99999] + $this->defaults())));
    }

    public function testButtonsBeyondButtonCountAreIgnored(): void
    {
        // Taste 3 ist fehlerhaft, liegt aber außerhalb der gewählten zwei Tasten.
        $roomButtonId = $this->createRoomButton(['Button3VariableID' => 99999, 'Button4VariableID' => $this->secondButtonId] + $this->defaults());

        $this->assertSame(102, $this->instanceStatus($roomButtonId));
        $this->assertArrayNotHasKey($this->secondButtonId, $this->roomButton($roomButtonId)->GetMessageListForTest());
        $this->expectException(Exception::class);
        MASS_PressButton($roomButtonId, 4);
    }

    public function testFormOffersPlaylistsOfRoomPlayer(): void
    {
        $elements = $this->formElements($this->createRoomButton($this->defaults()));

        $expected = [['caption' => '-', 'value' => 0], ['caption' => '500 Tracks', 'value' => 4], ['caption' => 'Chill', 'value' => 9]];
        foreach (['Button1Playlist', 'Button1LongPressPlaylist', 'Button8Playlist'] as $name) {
            $this->assertSame($expected, $elements[$name]['options'], $name);
        }
    }

    public function testFormShowsSelectedNumberOfButtons(): void
    {
        $elements = $this->formElements($this->createRoomButton(['ButtonCount' => 4] + $this->defaults()));

        for ($button = 1; $button <= 8; $button++) {
            $this->assertSame($button <= 4, $elements['Button' . $button]['visible'], 'Taste ' . $button);
        }
    }

    public function testFormOffersOnlySelectedButtonsForTesting(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $form = json_decode($this->roomButton($roomButtonId)->GetConfigurationForm(), true);
        $testButton = array_values(array_filter($form['actions'], static function (array $action): bool {
            return ($action['name'] ?? '') === 'TestButton';
        }))[0];

        $this->assertSame([1, 2], array_column($testButton['options'], 'value'));
    }

    public function testFormShowsFieldsOfAction(): void
    {
        $elements = $this->formElements($this->createRoomButton([
            'Button2VariableID' => $this->secondButtonId,
            'Button2Action'     => self::ACTION_RADIO,
            'Button3Action'     => self::ACTION_VOLUME_UP
        ] + $this->defaults()));

        $this->assertSame(
            [['caption' => '-', 'value' => 0], ['caption' => 'Radio Bob', 'value' => 7], ['caption' => 'SWR3', 'value' => 8]],
            $elements['Button2Radio']['options']
        );
        foreach (['SourcePlayerID', 'Playlist', 'LongPressPlaylist'] as $field) {
            $this->assertTrue($elements['Button1' . $field]['visible'], $field);
            $this->assertFalse($elements['Button2' . $field]['visible'], $field);
            $this->assertFalse($elements['Button3' . $field]['visible'], $field);
        }
        foreach (['Radio', 'LongPressRadio'] as $field) {
            $this->assertFalse($elements['Button1' . $field]['visible'], $field);
            $this->assertTrue($elements['Button2' . $field]['visible'], $field);
            $this->assertFalse($elements['Button3' . $field]['visible'], $field);
        }
        $this->assertTrue($elements['Button2LongPressVariableID']['visible']);
        $this->assertFalse($elements['Button3LongPressVariableID']['visible']);
        $this->assertArrayNotHasKey('visible', $elements['Button3LedVariableID']);
    }

    public function testButtonsAndPlaybackOfRoomAreWatched(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['Button1LedVariableID' => $ledId, 'Button2VariableID' => $this->secondButtonId] + $this->defaults());

        $messages = $this->roomButton($roomButtonId)->GetMessageListForTest();

        $this->assertSame([VM_UPDATE], $messages[$this->buttonId]);
        $this->assertSame([VM_UPDATE], $messages[$this->secondButtonId]);
        $this->assertSame([VM_UPDATE], $messages[$this->transportId($this->bathId)]);
        $this->assertSame([VM_UPDATE], $messages[IPS_GetObjectIDByIdent('NowTitle', $this->bathId)]);
        $this->assertArrayNotHasKey($this->transportId($this->officeId), $messages);
        $this->assertArrayNotHasKey($this->longPressId, $messages);
    }

    public function testLongPressVariableIsWatchedOnlyForMediaButtons(): void
    {
        $roomButtonId = $this->createRoomButton($this->longPressDefaults());
        $this->assertSame([VM_UPDATE], $this->roomButton($roomButtonId)->GetMessageListForTest()[$this->longPressId]);

        $controlButtonId = $this->createRoomButton(['Button1Action' => self::ACTION_VOLUME_UP] + $this->longPressDefaults());
        $this->assertArrayNotHasKey($this->longPressId, $this->roomButton($controlButtonId)->GetMessageListForTest());
    }

    // Migration der früheren Instanz mit einer Taste

    public function testSettingsOfSingleButtonInstanceBecomeButtonOne(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = IPS_CreateInstance(self::ROOM_BUTTON_MODULE_ID);
        $this->roomButton($roomButtonId)->ApplyPersistence([
            'configuration' => [
                'RoomPlayerID'         => $this->bathId,
                'Content'              => self::ACTION_RADIO,
                'ButtonVariableID'     => $this->buttonId,
                'SourcePlayerID'       => $this->officeId,
                'StartPlaylist'        => 4,
                'LongPressVariableID'  => $this->longPressId,
                'LongPressPlaylist'    => 9,
                'StartRadio'           => 7,
                'LongPressRadio'       => 8,
                'LedVariableID'        => $ledId,
                'PauseCountsAsPlaying' => true
            ],
            'attributes' => ['Mode' => 'started']
        ]);

        $this->assertTrue(IPS\InstanceManager::migrateInstance($roomButtonId));
        IPS_ApplyChanges($roomButtonId);

        $expected = [
            'Button1VariableID'          => $this->buttonId,
            'Button1Action'              => self::ACTION_RADIO,
            'Button1SourcePlayerID'      => $this->officeId,
            'Button1Playlist'            => 4,
            'Button1Radio'               => 7,
            'Button1LongPressVariableID' => $this->longPressId,
            'Button1LongPressPlaylist'   => 9,
            'Button1LongPressRadio'      => 8,
            'Button1LedVariableID'       => $ledId,
            'RoomPlayerID'               => $this->bathId,
            'PauseCountsAsPlaying'       => true,
            'ButtonCount'                => 2
        ];
        foreach ($expected as $name => $value) {
            $this->assertSame($value, IPS_GetProperty($roomButtonId, $name), $name);
        }
        $this->assertSame(1, $this->roomButton($roomButtonId)->ReadAttributeForTest('ActiveButton'));
        $this->assertSame('started', $this->roomButton($roomButtonId)->ReadAttributeForTest('Mode'));
        $this->assertArrayNotHasKey('ButtonVariableID', $this->roomButton($roomButtonId)->GetPersistence()['configuration']);
        $this->assertSame(102, $this->instanceStatus($roomButtonId));

        // Ein weiterer Start ändert nichts mehr.
        $this->assertFalse(IPS\InstanceManager::migrateInstance($roomButtonId));
    }

    public function testMigrationDoesNotOverwriteConfiguredButtonOne(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->roomButton($roomButtonId)->ApplyPersistence([
            'configuration' => ['ButtonVariableID' => $this->secondButtonId] + $this->defaults()
        ]);

        $this->assertFalse(IPS\InstanceManager::migrateInstance($roomButtonId));
        $this->assertSame($this->buttonId, IPS_GetProperty($roomButtonId, 'Button1VariableID'));
    }

    public function testMigrationKeepsValuesOfUnexpectedType(): void
    {
        $roomButtonId = IPS_CreateInstance(self::ROOM_BUTTON_MODULE_ID);
        $this->roomButton($roomButtonId)->ApplyPersistence([
            'configuration' => ['ButtonVariableID' => $this->buttonId, 'StartPlaylist' => 'kaputt']
        ]);

        $this->assertTrue(IPS\InstanceManager::migrateInstance($roomButtonId));

        $configuration = $this->roomButton($roomButtonId)->GetPersistence()['configuration'];
        $this->assertSame($this->buttonId, $configuration['Button1VariableID']);
        $this->assertSame(0, $configuration['Button1Playlist']);
        $this->assertSame('kaputt', $configuration['StartPlaylist']);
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
        // Der Raum spielt noch nicht: nach Ablauf der Startphase wird die Zuordnung erneut geprüft.
        $this->assertSame(self::START_GRACE_SECONDS * 1000, $this->roomButton($roomButtonId)->GetTimerIntervalForTest('Process'));
    }

    public function testPressesOfDifferentButtonsAreProcessedInOrder(): void
    {
        $roomButtonId = $this->createRoomButton($this->twoPlaylistButtons());
        $this->simulateHttpResult('player_queues/play_media', null);

        $this->roomButton($roomButtonId)->MessageSink(1, $this->secondButtonId, VM_UPDATE, [true, false, false]);
        $this->roomButton($roomButtonId)->MessageSink(1, $this->buttonId, VM_UPDATE, [true, false, false]);
        $this->roomButton($roomButtonId)->MessageSink(1, $this->buttonId, VM_UPDATE, [true, false, false]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $media = array_column(array_column(array_values(array_filter($this->httpCalls(), static function (array $call): bool {
            return $call['command'] === 'player_queues/play_media';
        })), 'args'), 'media');
        $this->assertSame(['library://playlist/9', 'library://playlist/4'], $media);
    }

    public function testPressWithoutPlaybackStartsPlaylistAndNextPressStops(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/play_media', null);

        MASS_PressButton($roomButtonId, 1);
        $this->assertSame('library://playlist/4', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 1);

        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testPressTakesOverPlaybackAndNextPressReturnsIt(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setTransport($this->officeId, self::PLAYING);

        MASS_PressButton($roomButtonId, 1);
        $this->assertSame(
            ['source_queue_id' => 'queue-office', 'target_queue_id' => 'queue-bath'],
            $this->lastCall('player_queues/transfer')['args']
        );

        $this->setTransport($this->officeId, self::IDLE);
        $this->setTransport($this->bathId, self::PLAYING);
        MASS_PressButton($roomButtonId, 1);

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
        MASS_PressButton($roomButtonId, 1);

        // Im Zimmer wurde inzwischen etwas Neues gestartet; das darf nicht überschrieben werden.
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 1);

        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testPauseCountsAsPlayingOnlyWhenEnabled(): void
    {
        $this->simulateHttpResult('player_queues/play_media', null);
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setTransport($this->officeId, self::PAUSED);

        MASS_PressButton($this->createRoomButton($this->defaults()), 1);
        $this->assertSame('library://playlist/4', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->clearHttpCalls();
        MASS_PressButton($this->createRoomButton(['PauseCountsAsPlaying' => true] + $this->defaults()), 1);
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
        $roomButtonId = $this->createRoomButton(['Button1VariableID' => 0] + $this->defaults());

        $this->roomButton($roomButtonId)->MessageSink(1, $this->buttonId, VM_UPDATE, [true, false, false]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([], $this->httpCalls());
        $this->expectException(Exception::class);
        MASS_PressButton($roomButtonId, 1);
    }

    // Mehrere Tasten

    public function testOtherButtonReplacesPlaybackAndOnlyItsLedIsOn(): void
    {
        $ledId = $this->createLed();
        $secondLedId = IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led2'));
        $roomButtonId = $this->createRoomButton([
            'Button1LedVariableID' => $ledId,
            'Button2LedVariableID' => $secondLedId
        ] + $this->twoPlaylistButtons());
        $this->simulateHttpResult('player_queues/play_media', null);

        MASS_PressButton($roomButtonId, 1);
        $this->setMediaType($this->bathId, 'track');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        IPS_RequestAction($roomButtonId, 'Process', 0);
        $this->assertSame([['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led', 'muted' => true]]], $this->httpCalls());

        // Taste 2 ersetzt die Playlist von Taste 1, statt sie zu stoppen.
        SetValue($ledId, true);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 2);
        IPS_RequestAction($roomButtonId, 'Process', 0);
        $this->assertSame([
            ['command' => 'player_queues/get_active_queue', 'args' => ['player_id' => 'bath']],
            ['command' => 'player_queues/play_media', 'args' => ['queue_id' => 'queue-bath', 'media' => 'library://playlist/9', 'option' => 'replace']],
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led', 'muted' => false]],
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => true]]
        ], $this->httpCalls());

        // Der nächste Druck auf Taste 2 stoppt.
        SetValue($ledId, false);
        SetValue($secondLedId, true);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 2);
        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testPlaybackStartedElsewhereLightsAllButtonsOfItsKind(): void
    {
        $ledId = $this->createLed();
        $secondLedId = IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led2'));
        $radioLedId = IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led3'));
        $roomButtonId = $this->createRoomButton([
            'ButtonCount'          => 4,
            'Button1LedVariableID' => $ledId,
            'Button2LedVariableID' => $secondLedId,
            'Button3VariableID'    => $this->longPressId,
            'Button3Action'        => self::ACTION_RADIO,
            'Button3Radio'         => 7,
            'Button3LedVariableID' => $radioLedId
        ] + $this->twoPlaylistButtons());

        $this->setMediaType($this->bathId, 'track');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led', 'muted' => true]],
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => true]]
        ], $this->httpCalls());

        // Eine leuchtende Taste stoppt die fremde Wiedergabe.
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 2);
        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testAssignmentSurvivesShortStopAfterStart(): void
    {
        $ledId = $this->createLed();
        $secondLedId = IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led2'));
        $roomButtonId = $this->createRoomButton([
            'Button1LedVariableID' => $ledId,
            'Button2LedVariableID' => $secondLedId
        ] + $this->twoPlaylistButtons());
        $this->simulateHttpResult('player_queues/play_media', null);
        $this->setMediaType($this->bathId, 'track');

        // Beim Wechsel der Playlist meldet der Raum kurz Stopp.
        MASS_PressButton($roomButtonId, 2);
        $this->setTransport($this->bathId, self::IDLE);
        IPS_RequestAction($roomButtonId, 'Process', 0);
        MusicAssistantRoomButtonStubCompat::$now += 2;
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame(2, $this->roomButton($roomButtonId)->ReadAttributeForTest('ActiveButton'));
        $this->assertSame([['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => true]]], $this->httpCalls());
    }

    public function testAssignmentEndsWhenRoomStops(): void
    {
        $roomButtonId = $this->createRoomButton($this->twoPlaylistButtons());
        $this->simulateHttpResult('player_queues/play_media', null);
        MASS_PressButton($roomButtonId, 2);
        $this->setTransport($this->bathId, self::PLAYING);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        MusicAssistantRoomButtonStubCompat::$now += self::START_GRACE_SECONDS + 1;
        $this->setTransport($this->bathId, self::IDLE);
        $this->roomButton($roomButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::IDLE, true, self::PLAYING]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame(0, $this->roomButton($roomButtonId)->ReadAttributeForTest('ActiveButton'));
        $this->assertSame('', $this->roomButton($roomButtonId)->ReadAttributeForTest('Mode'));
    }

    public function testPausedPlaybackKeepsAssignment(): void
    {
        $roomButtonId = $this->createRoomButton($this->twoPlaylistButtons());
        $this->simulateHttpResult('player_queues/play_media', null);
        MASS_PressButton($roomButtonId, 2);

        MusicAssistantRoomButtonStubCompat::$now += self::START_GRACE_SECONDS + 1;
        $this->setTransport($this->bathId, self::PAUSED);
        $this->roomButton($roomButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::PAUSED, true, self::IDLE]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame(2, $this->roomButton($roomButtonId)->ReadAttributeForTest('ActiveButton'));
    }

    // Bedientasten

    public function testControlButtonsOperateRoomPlayer(): void
    {
        $roomButtonId = $this->createRoomButton([
            'ButtonCount'       => 4,
            'Button1Action'     => self::ACTION_VOLUME_UP,
            'Button2VariableID' => $this->secondButtonId,
            'Button2Action'     => self::ACTION_NEXT,
            'Button3VariableID' => $this->longPressId,
            'Button3Action'     => self::ACTION_PLAY_PAUSE
        ] + $this->defaults());
        $this->simulateHttpResult('players/cmd/group_volume_up', null);
        $this->simulateHttpResult('players/cmd/next', null);
        $this->simulateHttpResult('players/cmd/play', null);
        $this->simulateHttpResult('players/cmd/pause', null);

        MASS_PressButton($roomButtonId, 1);
        MASS_PressButton($roomButtonId, 2);
        MASS_PressButton($roomButtonId, 3);
        $this->setTransport($this->bathId, self::PLAYING);
        MASS_PressButton($roomButtonId, 3);

        $this->assertSame(
            ['players/cmd/group_volume_up', 'players/cmd/next', 'players/cmd/play', 'players/cmd/pause'],
            array_column($this->httpCalls(), 'command')
        );
        $this->assertSame(0, $this->roomButton($roomButtonId)->ReadAttributeForTest('ActiveButton'));
    }

    public function testLedOfControlButtonShowsAnyPlayback(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['Button1Action' => self::ACTION_PLAY_PAUSE, 'Button1LedVariableID' => $ledId] + $this->defaults());

        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led', 'muted' => true]]], $this->httpCalls());
    }

    public function testControlButtonHasNoLongPress(): void
    {
        $roomButtonId = $this->createRoomButton(['Button1Action' => self::ACTION_VOLUME_UP] + $this->longPressDefaults());

        MASS_PressButtonLong($roomButtonId, 1);

        $this->assertSame([], $this->httpCalls());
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
        MASS_PressButton($roomButtonId, 1);
        $this->setTransport($this->officeId, self::IDLE);
        $this->setTransport($this->bathId, self::PLAYING);

        $this->clearHttpCalls();
        MASS_PressButtonLong($roomButtonId, 1);
        $this->assertSame('library://playlist/9', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 1);
        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testLongPressWithoutPlaylistDoesNothing(): void
    {
        $roomButtonId = $this->createRoomButton(['Button1LongPressVariableID' => $this->longPressId] + $this->defaults());

        MASS_PressButtonLong($roomButtonId, 1);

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
        $roomButtonId = $this->createRoomButton(['Button1SourcePlayerID' => $this->bathId] + $this->radioDefaults());

        $this->assertSame(102, $this->instanceStatus($roomButtonId));
    }

    public function testRadioPressStartsStationAndNextPressStops(): void
    {
        $roomButtonId = $this->createRoomButton($this->radioDefaults());
        $this->simulateHttpResult('player_queues/play_media', null);

        MASS_PressButton($roomButtonId, 1);
        $this->assertSame('library://radio/7', $this->lastCall('player_queues/play_media')['args']['media']);

        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 1);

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

        MASS_PressButton($roomButtonId, 1);

        $this->assertSame(['player_queues/get_active_queue', 'player_queues/play_media'], array_column($this->httpCalls(), 'command'));
        $this->assertSame('library://radio/7', $this->lastCall('player_queues/play_media')['args']['media']);
    }

    public function testRadioLongPressSwitchesToSecondStation(): void
    {
        $roomButtonId = $this->createRoomButton(['Button1LongPressVariableID' => $this->longPressId, 'Button1LongPressRadio' => 8] + $this->radioDefaults());
        $this->simulateHttpResult('player_queues/play_media', null);
        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();

        MASS_PressButtonLong($roomButtonId, 1);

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

        MASS_PressButton($roomButtonId, 1);

        $this->assertSame(['player_queues/get_active_queue', 'player_queues/get_active_queue', 'player_queues/transfer'], array_column($this->httpCalls(), 'command'));
        $this->assertSame('queue-office', $this->lastCall('player_queues/transfer')['args']['source_queue_id']);
    }

    public function testRadioReplacingTakenOverMusicPreventsReturn(): void
    {
        $roomButtonId = $this->createRoomButton($this->defaults());
        $this->simulateHttpResult('player_queues/transfer', null);
        $this->setTransport($this->officeId, self::PLAYING);
        MASS_PressButton($roomButtonId, 1);
        $this->setTransport($this->officeId, self::IDLE);

        // Radio ersetzt die übernommene Musik von außen; die Instanz bemerkt das am Titel.
        MusicAssistantRoomButtonStubCompat::$now += self::START_GRACE_SECONDS + 1;
        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->roomButton($roomButtonId)->MessageSink(1, IPS_GetObjectIDByIdent('NowTitle', $this->bathId), VM_UPDATE, ['Title radio', true, '']);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        // Danach wird in der App wieder Musik gestartet: die Taste stoppt sie, statt sie ins Zimmer zu schicken.
        $this->setMediaType($this->bathId, 'track');
        $this->clearHttpCalls();
        MASS_PressButton($roomButtonId, 1);

        $this->assertSame([['command' => 'players/cmd/stop', 'args' => ['player_id' => 'bath']]], $this->httpCalls());
    }

    public function testLedsShowOnlyTheirOwnContent(): void
    {
        $musicLedId = $this->createLed();
        $radioLedId = IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led2'));
        $roomButtonId = $this->createRoomButton([
            'Button1LedVariableID' => $musicLedId,
            'Button2VariableID'    => $this->secondButtonId,
            'Button2Action'        => self::ACTION_RADIO,
            'Button2Radio'         => 7,
            'Button2LedVariableID' => $radioLedId
        ] + $this->defaults());

        $this->setMediaType($this->bathId, 'radio');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        $this->roomButton($roomButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::PLAYING, true, self::IDLE]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => true]]], $this->httpCalls());

        // Musik ersetzt das Radio: die Musik-LED geht an, die Radio-LED aus.
        SetValue($radioLedId, true);
        $this->setMediaType($this->bathId, 'track');
        $this->clearHttpCalls();
        $this->roomButton($roomButtonId)->MessageSink(1, IPS_GetObjectIDByIdent('NowTitle', $this->bathId), VM_UPDATE, ['Title track', true, '']);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led', 'muted' => true]],
            ['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => false]]
        ], $this->httpCalls());
    }

    // LED

    public function testLedFollowsPlaybackOfRoom(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['Button1LedVariableID' => $ledId] + $this->defaults());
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
        $roomButtonId = $this->createRoomButton(['Button1LedVariableID' => $ledId] + $this->defaults());

        $this->roomButton($roomButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::IDLE, false, self::IDLE]);
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([], $this->httpCalls());
    }

    public function testFailingLedDoesNotStopOtherLeds(): void
    {
        // Die erste LED hat keine Aktion; ihr Schaltbefehl scheitert.
        $ledId = IPS_CreateVariable(VARIABLETYPE_BOOLEAN);
        $secondLedId = IPS_GetObjectIDByIdent('Mute', $this->createRoomPlayer('led2'));
        $roomButtonId = $this->createRoomButton([
            'Button1LedVariableID' => $ledId,
            'Button2LedVariableID' => $secondLedId
        ] + $this->twoPlaylistButtons());

        $this->setMediaType($this->bathId, 'track');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame(
            [['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led2', 'muted' => true]]],
            $this->httpCalls()
        );
        $this->assertStringContainsString(
            'Switching the LED failed',
            json_encode(IPS\LogServer::getLogMessages((string)$roomButtonId))
        );
    }

    public function testUnavailablePlayerDelaysLedWithoutError(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['Button1LedVariableID' => $ledId] + $this->defaults());
        $this->simulateHttpResult('player_queues/play_media', null);
        MASS_PressButton($roomButtonId, 1);
        $this->setMediaType($this->bathId, 'track');
        $this->setTransport($this->bathId, self::PLAYING);
        $this->clearHttpCalls();

        // Während des Library-Updates ist die Schnittstelle des Players noch nicht verfügbar.
        MusicAssistantRoomButtonStubCompat::$playerUnavailable = true;
        MusicAssistantRoomButtonStubCompat::$now += self::START_GRACE_SECONDS + 1;
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([], $this->httpCalls());
        $this->assertSame(5000, $this->roomButton($roomButtonId)->GetTimerIntervalForTest('Process'));
        $this->assertSame([], IPS\LogServer::getLogMessages((string)$roomButtonId));
        $this->assertSame(1, $this->roomButton($roomButtonId)->ReadAttributeForTest('ActiveButton'));

        MusicAssistantRoomButtonStubCompat::$playerUnavailable = false;
        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame([['command' => 'players/cmd/volume_mute', 'args' => ['player_id' => 'led', 'muted' => true]]], $this->httpCalls());
        $this->assertSame(1, $this->roomButton($roomButtonId)->ReadAttributeForTest('ActiveButton'));
        $this->assertSame([], IPS\LogServer::getLogMessages((string)$roomButtonId));
    }

    public function testPermanentlyUnavailablePlayerIsLoggedAfterRetries(): void
    {
        $ledId = $this->createLed();
        $roomButtonId = $this->createRoomButton(['Button1LedVariableID' => $ledId] + $this->defaults());
        $this->setTransport($this->bathId, self::PLAYING);
        MusicAssistantRoomButtonStubCompat::$playerUnavailable = true;

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->roomButton($roomButtonId)->MessageSink(1, $this->transportId($this->bathId), VM_UPDATE, [self::PLAYING, true, self::IDLE]);
            IPS_RequestAction($roomButtonId, 'Process', 0);
            $this->assertSame(5000, $this->roomButton($roomButtonId)->GetTimerIntervalForTest('Process'));
        }
        $this->assertSame([], IPS\LogServer::getLogMessages((string)$roomButtonId));

        IPS_RequestAction($roomButtonId, 'Process', 0);

        $this->assertSame(0, $this->roomButton($roomButtonId)->GetTimerIntervalForTest('Process'));
        $this->assertStringContainsString(
            'is not available',
            json_encode(IPS\LogServer::getLogMessages((string)$roomButtonId))
        );
        $this->assertSame([], $this->httpCalls());
    }

    // Hilfsfunktionen

    private function defaults(): array
    {
        return [
            'RoomPlayerID'          => $this->bathId,
            'Button1VariableID'     => $this->buttonId,
            'Button1SourcePlayerID' => $this->officeId,
            'Button1Playlist'       => 4
        ];
    }

    // Zwei Musiktasten ohne Quell-Player mit verschiedenen Playlists.
    private function twoPlaylistButtons(): array
    {
        return [
            'RoomPlayerID'      => $this->bathId,
            'Button1VariableID' => $this->buttonId,
            'Button1Playlist'   => 4,
            'Button2VariableID' => $this->secondButtonId,
            'Button2Playlist'   => 9
        ];
    }

    private function radioDefaults(): array
    {
        return [
            'RoomPlayerID'      => $this->bathId,
            'Button1VariableID' => $this->buttonId,
            'Button1Action'     => self::ACTION_RADIO,
            'Button1Radio'      => 7
        ];
    }

    private function longPressDefaults(): array
    {
        return ['Button1LongPressVariableID' => $this->longPressId, 'Button1LongPressPlaylist' => 9] + $this->defaults();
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

    // Formularfelder nach Namen, auch innerhalb der Abschnitte der Tasten.
    private function formElements(int $instanceId): array
    {
        $form = json_decode(IPS\InstanceManager::getInstanceInterface($instanceId)->GetConfigurationForm(), true);
        $elements = [];
        $collect = static function (array $items) use (&$collect, &$elements): void {
            foreach ($items as $element) {
                if (isset($element['name'])) {
                    $elements[$element['name']] = $element;
                }
                if (isset($element['items'])) {
                    $collect($element['items']);
                }
            }
        };
        $collect($form['elements']);
        return $elements;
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
