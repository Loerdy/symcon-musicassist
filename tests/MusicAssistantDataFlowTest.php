<?php

declare(strict_types=1);

include_once __DIR__ . '/MusicAssistantTestCase.php';

class MusicAssistantDataFlowTest extends MusicAssistantTestCase
{
    private const PLAYER_ID = 'player-1';
    private const QUEUE_ID = 'queue-1';

    public function testRegisteredPlayerIsResynchronizedAfterAuthentication(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);

        $this->authenticateAndRegister($connectionId, $playerInstanceId);

        $this->assertSame(['player_id' => self::PLAYER_ID], $this->lastSentMessage($connectionId, 'players/get')['args']);
        $this->assertSame(
            ['player_id' => self::PLAYER_ID],
            $this->lastSentMessage($connectionId, 'player_queues/get_active_queue')['args']
        );
    }

    public function testPlayerUpdatedSetsVolumeAndMute(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);

        $this->sendPlayerUpdated($connectionId, self::PLAYER_ID, ['volume_level' => 37, 'volume_muted' => true]);

        $this->assertSame(37, GetValue($this->variableId($playerInstanceId, 'VolumeLevel')));
        $this->assertTrue(GetValue($this->variableId($playerInstanceId, 'Mute')));
    }

    public function testDataForUnavailableInstanceIsDiscarded(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);

        MusicAssistantPlayerStubCompat::$interfaceUnavailable = true;
        try {
            $this->sendPlayerUpdated($connectionId, self::PLAYER_ID, ['volume_level' => 37, 'volume_muted' => true]);
        } finally {
            MusicAssistantPlayerStubCompat::$interfaceUnavailable = false;
        }
        $this->assertNotSame(37, GetValue($this->variableId($playerInstanceId, 'VolumeLevel')));

        $this->sendPlayerUpdated($connectionId, self::PLAYER_ID, ['volume_level' => 37, 'volume_muted' => true]);
        $this->assertSame(37, GetValue($this->variableId($playerInstanceId, 'VolumeLevel')));
    }

    public function testPlayerUpdatedForOtherPlayerIsIgnored(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);

        $this->sendPlayerUpdated($connectionId, 'player-2', ['volume_level' => 37, 'volume_muted' => true]);

        $this->assertSame(0, GetValue($this->variableId($playerInstanceId, 'VolumeLevel')));
        $this->assertFalse(GetValue($this->variableId($playerInstanceId, 'Mute')));
    }

    public function testPlayerUpdatedBeforeAuthenticationIsIgnored(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->sendGreeting($connectionId);

        $this->sendPlayerUpdated($connectionId, self::PLAYER_ID, ['volume_level' => 37]);

        $this->assertSame(0, GetValue($this->variableId($playerInstanceId, 'VolumeLevel')));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function metadataProvider(): array
    {
        return [
            'ASCII'          => ['Paranoid', 'Black Sabbath', 'Paranoid'],
            'Umlauts'        => ['Für Elise', 'Ludwig van Beethoven', 'Klavierstücke – Größte Werke'],
            'Special chars'  => ['Rock & Roll "Live" <Edit>', 'AC/DC', 'If You Want Blood \'78'],
            'Unicode'        => ['Ágætis byrjun ♫', 'Sigur Rós', '東京 🎵 Ñoño']
        ];
    }

    /**
     * @dataProvider metadataProvider
     */
    public function testQueueMetadataKeepsEncoding(string $title, string $artist, string $album): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $queueRequest = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');

        $this->receiveFromServer($connectionId, [
            'message_id' => $queueRequest['message_id'],
            'result'     => $this->playerQueue([
                'state'        => 'playing',
                'current_item' => [
                    'queue_id'      => self::QUEUE_ID,
                    'queue_item_id' => 'item-1',
                    'name'          => $title,
                    'media_item'    => [
                        'name'    => $title,
                        'artists' => [['name' => $artist]],
                        'album'   => ['name' => $album]
                    ]
                ]
            ])
        ]);

        $this->assertSame($title, GetValue($this->variableId($playerInstanceId, 'NowTitle')));
        $this->assertSame($artist, GetValue($this->variableId($playerInstanceId, 'NowArtist')));
        $this->assertSame($album, GetValue($this->variableId($playerInstanceId, 'NowAlbum')));
        $this->assertSame(2, GetValue($this->variableId($playerInstanceId, 'Transport')));
    }

    public function testQueueUpdatedReachesPlayerAfterResync(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $queueRequest = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');
        $this->receiveFromServer($connectionId, [
            'message_id' => $queueRequest['message_id'],
            'result'     => $this->playerQueue(['state' => 'playing'])
        ]);

        $this->receiveFromServer($connectionId, [
            'event'     => 'queue_updated',
            'object_id' => self::QUEUE_ID,
            'data'      => ['state' => 'paused', 'shuffle_enabled' => true, 'repeat_mode' => 'all']
        ]);

        $this->assertSame(3, GetValue($this->variableId($playerInstanceId, 'Transport')));
        $this->assertTrue(GetValue($this->variableId($playerInstanceId, 'Shuffle')));
        $this->assertSame(1, GetValue($this->variableId($playerInstanceId, 'Repeat')));
    }

    public function testQueueResponseFromPreviousSessionIsIgnored(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $staleRequest = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');

        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->receiveFromServer($connectionId, [
            'message_id' => $staleRequest['message_id'],
            'result'     => $this->playerQueue(['state' => 'playing'])
        ]);

        $this->assertSame(0, GetValue($this->variableId($playerInstanceId, 'Transport')));
    }

    public function testQueueUpdatedWithoutMappingRequestsActiveQueue(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->failResyncQueueRequest($connectionId);
        $requestsBefore = $this->countSent($connectionId, 'player_queues/get_active_queue');

        $this->sendQueueUpdated($connectionId, self::PLAYER_ID, ['state' => 'playing']);

        $this->assertSame(0, GetValue($this->variableId($playerInstanceId, 'Transport')));
        $this->assertSame($requestsBefore + 1, $this->countSent($connectionId, 'player_queues/get_active_queue'));
        $recovery = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');
        $this->assertSame(['player_id' => self::PLAYER_ID], $recovery['args']);

        $this->receiveFromServer($connectionId, [
            'message_id' => $recovery['message_id'],
            'result'     => $this->playerQueue(['queue_id' => self::PLAYER_ID, 'state' => 'playing'])
        ]);
        $this->assertSame(2, GetValue($this->variableId($playerInstanceId, 'Transport')));

        $this->sendQueueUpdated($connectionId, self::PLAYER_ID, ['state' => 'paused']);
        $this->assertSame(3, GetValue($this->variableId($playerInstanceId, 'Transport')));
    }

    public function testQueueRecoveryIsThrottled(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->failResyncQueueRequest($connectionId);
        $this->sendQueueUpdated($connectionId, self::PLAYER_ID, ['state' => 'playing']);
        $recovery = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');
        $this->receiveFromServer($connectionId, [
            'message_id' => $recovery['message_id'],
            'error_code' => 'player_not_found'
        ]);
        $requestsBefore = $this->countSent($connectionId, 'player_queues/get_active_queue');

        $this->sendQueueUpdated($connectionId, self::PLAYER_ID, ['state' => 'playing']);

        $this->assertSame($requestsBefore, $this->countSent($connectionId, 'player_queues/get_active_queue'));
    }

    public function testQueueUpdatedForForeignQueueDoesNotRequestQueue(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->failResyncQueueRequest($connectionId);
        $requestsBefore = $this->countSent($connectionId, 'player_queues/get_active_queue');

        $this->sendQueueUpdated($connectionId, 'unknown-queue', ['state' => 'playing']);

        $this->assertSame($requestsBefore, $this->countSent($connectionId, 'player_queues/get_active_queue'));
    }

    public function testRegistrationWithoutMappingRequestsActiveQueue(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->failResyncQueueRequest($connectionId);
        $requestsBefore = $this->countSent($connectionId, 'player_queues/get_active_queue');

        $this->notifyConnectionStatus($connectionId, $playerInstanceId);

        $this->assertSame($requestsBefore + 1, $this->countSent($connectionId, 'player_queues/get_active_queue'));
    }

    public function testRegistrationWithMappingDoesNotRequestQueueAgain(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->answerResyncSnapshots($connectionId);
        $requestsBefore = $this->countSent($connectionId, 'player_queues/get_active_queue');

        $this->notifyConnectionStatus($connectionId, $playerInstanceId);

        $this->assertSame($requestsBefore, $this->countSent($connectionId, 'player_queues/get_active_queue'));
    }

    public function testTimedOutQueueRequestKeepsMapping(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->answerResyncSnapshots($connectionId);
        $requestsBefore = $this->countSent($connectionId, 'player_queues/get_active_queue');
        // Erste Gruppeninformation nach dem Resync: die Connection fragt die aktive Queue erneut an.
        $this->sendPlayerUpdated($connectionId, self::PLAYER_ID, ['group_members' => []]);
        $this->assertSame($requestsBefore + 1, $this->countSent($connectionId, 'player_queues/get_active_queue'));

        $this->agePendingQueueRequests($connectionId, 31);
        $this->connection($connectionId)->CheckConnection();
        $this->assertSame([], $this->connectionBuffer($connectionId, 'PendingQueueRequests'));

        $this->sendQueueUpdated($connectionId, self::PLAYER_ID, ['state' => 'paused']);
        $this->assertSame(3, GetValue($this->variableId($playerInstanceId, 'Transport')));
    }

    public function testQueueRequestIsNotExpiredBeforeTimeout(): void
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        $this->authenticateAndRegister($connectionId, $playerInstanceId);
        $this->answerResyncSnapshots($connectionId);
        $this->sendPlayerUpdated($connectionId, self::PLAYER_ID, ['group_members' => []]);

        $this->agePendingQueueRequests($connectionId, 20);
        $this->connection($connectionId)->CheckConnection();

        $this->assertCount(1, $this->connectionBuffer($connectionId, 'PendingQueueRequests'));
    }

    private function failResyncQueueRequest(int $connectionId): void
    {
        $queueRequest = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');
        $this->receiveFromServer($connectionId, [
            'message_id' => $queueRequest['message_id'],
            'error_code' => 'player_not_found'
        ]);
    }

    private function answerResyncSnapshots(int $connectionId): void
    {
        $playerRequest = $this->lastSentMessage($connectionId, 'players/get');
        $this->receiveFromServer($connectionId, [
            'message_id' => $playerRequest['message_id'],
            'result'     => ['player_id' => self::PLAYER_ID]
        ]);
        $queueRequest = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');
        $this->receiveFromServer($connectionId, [
            'message_id' => $queueRequest['message_id'],
            'result'     => $this->playerQueue(['queue_id' => self::PLAYER_ID, 'state' => 'playing'])
        ]);
    }

    private function sendQueueUpdated(int $connectionId, string $queueId, array $data): void
    {
        $this->receiveFromServer($connectionId, [
            'event'     => 'queue_updated',
            'object_id' => $queueId,
            'data'      => $data
        ]);
    }

    private function countSent(int $connectionId, string $command): int
    {
        return count(array_filter(
            $this->sentMessages($connectionId),
            static function (array $message) use ($command): bool {
                return ($message['command'] ?? null) === $command;
            }
        ));
    }

    // Der Test kann die Zeit nicht vorstellen; deshalb wird der Startzeitpunkt der offenen Anfragen zurückgesetzt.
    private function agePendingQueueRequests(int $connectionId, int $seconds): void
    {
        $pending = $this->connectionBuffer($connectionId, 'PendingQueueRequests');
        $this->assertNotEmpty($pending);
        foreach ($pending as $messageId => $request) {
            $pending[$messageId]['Started'] = time() - $seconds;
        }
        $setBuffer = new ReflectionMethod($this->connection($connectionId), 'SetBuffer');
        $setBuffer->setAccessible(true);
        $setBuffer->invoke($this->connection($connectionId), 'PendingQueueRequests', json_encode($pending, JSON_THROW_ON_ERROR));
    }

    private function connectionBuffer(int $connectionId, string $name): array
    {
        $getBuffer = new ReflectionMethod($this->connection($connectionId), 'GetBuffer');
        $getBuffer->setAccessible(true);

        return json_decode((string)$getBuffer->invoke($this->connection($connectionId), $name), true, 512, JSON_THROW_ON_ERROR);
    }

    private function authenticateAndRegister(int $connectionId, int $playerInstanceId): void
    {
        $this->authenticate($connectionId);
        $this->notifyConnectionStatus($connectionId, $playerInstanceId);
    }

    private function sendPlayerUpdated(int $connectionId, string $playerId, array $data): void
    {
        $this->receiveFromServer($connectionId, [
            'event'     => 'player_updated',
            'object_id' => $playerId,
            'data'      => $data
        ]);
    }

    private function playerQueue(array $data): array
    {
        return $data + [
            'queue_id'     => self::QUEUE_ID,
            'active'       => true,
            'display_name' => 'Wohnzimmer',
            'available'    => true,
            'items'        => 1
        ];
    }

    private function variableId(int $instanceId, string $ident): int
    {
        return IPS_GetObjectIDByIdent($ident, $instanceId);
    }
}
