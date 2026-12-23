<?php

declare(strict_types=1);

include_once __DIR__ . '/MusicAssistantTestCase.php';

class MusicAssistantPlayerTransferTest extends MusicAssistantTestCase
{
    public function testTransferVariableExistsOnlyWhenEnabled(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche', false);

        $this->assertFalse(@IPS_GetObjectIDByIdent('TransferTarget', $kitchenId));

        IPS_SetProperty($kitchenId, 'ShowTransfer', true);
        IPS_ApplyChanges($kitchenId);

        $this->assertSame(0, GetValue(IPS_GetObjectIDByIdent('TransferTarget', $kitchenId)));
    }

    public function testOptionsListOtherPlayersOfSameConnectionSortedByName(): void
    {
        $connectionId = $this->createConnection();
        $otherConnectionId = $this->createConnection('127.0.0.2');
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche');
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro');
        $bathId = $this->createNamedPlayer($connectionId, 'bath', 'Bad');
        $this->createNamedPlayer($otherConnectionId, 'garden', 'Garten');

        $this->assertSame(
            [0 => 'Select player', $bathId => 'Bad', $officeId => 'Büro'],
            $this->options($kitchenId)
        );
    }

    public function testNewPlayerAppearsInExistingSelections(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche');
        $this->assertSame([0 => 'Select player'], $this->options($kitchenId));

        // Die Anmeldung des neuen Players bei der Connection aktualisiert die Auswahl der übrigen Player.
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro', false);

        $this->assertSame([0 => 'Select player', $officeId => 'Büro'], $this->options($kitchenId));
    }

    public function testTileListsTransferTargetsOnlyWhenEnabled(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche', false);
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro', false);
        $bathId = $this->createNamedPlayer($connectionId, 'bath', 'Bad', false);

        $state = $this->tileState($kitchenId);
        $this->assertFalse($state['showTransfer']);
        $this->assertSame([], $state['transferTargets']);

        IPS_SetProperty($kitchenId, 'ShowTransfer', true);
        IPS_ApplyChanges($kitchenId);
        // Umbenennungen erscheinen in der Kachel sofort, da sie die Namen bei jedem Aufbau liest.
        IPS_SetName($officeId, 'Arbeitszimmer');

        $state = $this->tileState($kitchenId);
        $this->assertTrue($state['showTransfer']);
        $this->assertSame(
            [['value' => $officeId, 'label' => 'Arbeitszimmer'], ['value' => $bathId, 'label' => 'Bad']],
            $state['transferTargets']
        );
    }

    public function testTransferSendsSourceAndTargetQueue(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche');
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro');
        $this->simulateActiveQueues(['kitchen' => 'queue-kitchen', 'office' => 'queue-office']);
        $this->simulateHttpResult('player_queues/transfer', null);

        IPS_RequestAction($kitchenId, 'TransferTarget', $officeId);

        $this->assertSame(
            ['source_queue_id' => 'queue-kitchen', 'target_queue_id' => 'queue-office'],
            $this->lastCall('player_queues/transfer')
        );
        $this->assertSame(0, GetValue(IPS_GetObjectIDByIdent('TransferTarget', $kitchenId)));
    }

    public function testScriptFunctionTransfersPlayback(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche', false);
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro', false);
        $this->simulateActiveQueues(['kitchen' => 'queue-kitchen', 'office' => 'queue-office']);
        $this->simulateHttpResult('player_queues/transfer', null);

        IPS\InstanceManager::getInstanceInterface($kitchenId)->TransferPlayback($officeId);

        $this->assertSame(
            ['source_queue_id' => 'queue-kitchen', 'target_queue_id' => 'queue-office'],
            $this->lastCall('player_queues/transfer')
        );
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidTargetProvider(): array
    {
        return [
            'self'             => ['self'],
            'other connection' => ['other connection'],
            'missing'          => ['missing'],
            'no player id'     => ['no player id']
        ];
    }

    /**
     * @dataProvider invalidTargetProvider
     */
    public function testInvalidTargetSendsNoTransfer(string $case): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche', false);
        $targetId = match ($case) {
            'self'             => $kitchenId,
            'other connection' => $this->createNamedPlayer($this->createConnection('127.0.0.2'), 'garden', 'Garten', false),
            'missing'          => 99999,
            'no player id'     => $this->createNamedPlayer($connectionId, '', 'Leer', false)
        };
        $this->simulateActiveQueues(['kitchen' => 'queue-kitchen', 'garden' => 'queue-garden']);
        $this->simulateHttpResult('player_queues/transfer', null);

        try {
            IPS\InstanceManager::getInstanceInterface($kitchenId)->TransferPlayback($targetId);
            $this->fail('Transfer to an invalid target was not refused.');
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
        }

        $this->assertSame([], $this->httpCalls());
    }

    public function testSameQueueIsNotTransferred(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche', false);
        $memberId = $this->createNamedPlayer($connectionId, 'member', 'Mitglied', false);
        // Spielen beide Player dieselbe Gruppen-Queue, gibt es nichts zu übertragen.
        $this->simulateActiveQueues(['kitchen' => 'queue-group', 'member' => 'queue-group']);
        $this->simulateHttpResult('player_queues/transfer', null);

        $this->expectExceptionMessage('Source and target play the same queue.');
        try {
            IPS\InstanceManager::getInstanceInterface($kitchenId)->TransferPlayback($memberId);
        } finally {
            $this->assertNotContains('player_queues/transfer', array_column($this->httpCalls(), 'command'));
        }
    }

    public function testRefusedTransferIsLoggedAndSelectionReset(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche');
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro');
        $this->simulateActiveQueues(['kitchen' => 'queue-kitchen', 'office' => 'queue-office']);
        $this->simulateHttpApiError('player_queues/transfer');

        IPS_RequestAction($kitchenId, 'TransferTarget', $officeId);

        $this->assertSame(0, GetValue(IPS_GetObjectIDByIdent('TransferTarget', $kitchenId)));
        $log = json_encode(IPS\LogServer::getLogMessages((string)$kitchenId), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('Transfer failed', $log);
    }

    public function testDisconnectedPlayerDisappearsAfterUnregistration(): void
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche');
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro');
        $this->assertArrayHasKey($officeId, $this->options($kitchenId));

        // Wie beim Löschen oder Umhängen meldet sich der Player bei der Connection ab.
        IPS_DisconnectInstance($officeId);
        $this->forwardToConnection($connectionId, ['Command' => 'UnregisterPlayer', 'PlayerID' => 'office']);

        $this->assertSame([0 => 'Select player'], $this->options($kitchenId));
    }

    public function testRepeatedRegistrationDoesNotNotifyPlayers(): void
    {
        $connectionId = $this->createConnection();
        $this->createNamedPlayer($connectionId, 'kitchen', 'Küche');
        $debugBefore = count(IPS\DebugServer::getDebugMessages($connectionId));

        $this->forwardToConnection($connectionId, ['Command' => 'RegisterPlayer', 'PlayerID' => 'kitchen']);

        $debug = json_encode(array_slice(IPS\DebugServer::getDebugMessages($connectionId), $debugBefore), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Player registriert', $debug);
    }

    public function testTransferTargetShowsIdleItemImmediately(): void
    {
        [$kitchenId, $officeId, $connectionId] = $this->transferSetup();
        $this->simulateHttpResult('player_queues/transfer', null);

        IPS_RequestAction($kitchenId, 'TransferTarget', $officeId);
        $this->sendOfficeQueue($connectionId, 'idle', 'Übertragen');

        $this->assertSame('Übertragen', GetValue(IPS_GetObjectIDByIdent('NowTitle', $officeId)));
    }

    public function testIdleItemIsIgnoredWithoutTransfer(): void
    {
        [, $officeId, $connectionId] = $this->transferSetup();

        $this->sendOfficeQueue($connectionId, 'idle', 'Alter Titel');

        $this->assertSame('', GetValue(IPS_GetObjectIDByIdent('NowTitle', $officeId)));
    }

    public function testRefusedTransferWithdrawsExpectation(): void
    {
        [$kitchenId, $officeId, $connectionId] = $this->transferSetup();
        $this->simulateHttpApiError('player_queues/transfer');

        IPS_RequestAction($kitchenId, 'TransferTarget', $officeId);
        $this->sendOfficeQueue($connectionId, 'idle', 'Alter Titel');

        $this->assertSame('', GetValue(IPS_GetObjectIDByIdent('NowTitle', $officeId)));
    }

    public function testPlayingEndsTransferExpectation(): void
    {
        [$kitchenId, $officeId, $connectionId] = $this->transferSetup();
        $this->simulateHttpResult('player_queues/transfer', null);

        IPS_RequestAction($kitchenId, 'TransferTarget', $officeId);
        $this->sendOfficeQueue($connectionId, 'playing', 'Übertragen');
        $this->assertSame('Übertragen', GetValue(IPS_GetObjectIDByIdent('NowTitle', $officeId)));
        // Nach „playing“ gilt wieder die normale Regel: „idle“ blendet den Titel aus.
        $this->sendOfficeQueue($connectionId, 'idle', 'Alter Titel');

        $this->assertSame('', GetValue(IPS_GetObjectIDByIdent('NowTitle', $officeId)));
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private function transferSetup(): array
    {
        $connectionId = $this->createConnection();
        $kitchenId = $this->createNamedPlayer($connectionId, 'kitchen', 'Küche');
        $officeId = $this->createNamedPlayer($connectionId, 'office', 'Büro');
        // Queue-Zuordnung der Connection, damit queue_updated das Büro erreicht.
        $request = $this->lastSentMessage($connectionId, 'players/get');
        $this->receiveFromServer($connectionId, [
            'message_id' => $request['message_id'],
            'result'     => ['player_id' => 'office']
        ]);
        $request = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');
        $this->receiveFromServer($connectionId, [
            'message_id' => $request['message_id'],
            'result'     => [
                'queue_id'     => 'queue-office',
                'active'       => true,
                'display_name' => 'Büro',
                'available'    => true,
                'items'        => 0,
                'state'        => 'idle',
                'current_item' => null
            ]
        ]);
        $this->simulateActiveQueues(['kitchen' => 'queue-kitchen', 'office' => 'queue-office']);

        return [$kitchenId, $officeId, $connectionId];
    }

    private function sendOfficeQueue(int $connectionId, string $state, string $title): void
    {
        $this->receiveFromServer($connectionId, [
            'event'     => 'queue_updated',
            'object_id' => 'queue-office',
            'data'      => [
                'state'        => $state,
                'current_item' => [
                    'queue_id'      => 'queue-office',
                    'queue_item_id' => 'item-' . md5($title),
                    'name'          => $title,
                    'media_item'    => ['name' => $title]
                ]
            ]
        ]);
    }

    private function createNamedPlayer(int $connectionId, string $playerId, string $name, bool $showTransfer = true): int
    {
        // Player melden sich nur bei einer aktiven Connection an; erst dann verteilt sie „players_changed“.
        if (IPS_GetInstance($connectionId)['InstanceStatus'] !== 102) {
            $this->authenticate($connectionId);
        }
        $instanceId = IPS_CreateInstance(self::PLAYER_MODULE_ID);
        IPS_SetName($instanceId, $name);
        IPS_SetProperty($instanceId, 'PlayerID', $playerId);
        IPS_SetProperty($instanceId, 'ShowTransfer', $showTransfer);
        IPS_ConnectInstance($instanceId, $connectionId);
        IPS_ApplyChanges($instanceId);
        $this->clearHttpCalls();

        return $instanceId;
    }

    /**
     * @param array<string, string> $queues PlayerID => QueueID
     */
    private function simulateActiveQueues(array $queues): void
    {
        MusicAssistantConnectionHttpStub::$responses['player_queues/get_active_queue'] = static function (array $args) use ($queues): array {
            $result = ['queue_id' => $queues[$args['player_id']] ?? ''];
            return [
                'raw'       => ['result' => $result],
                'result'    => $result,
                'success'   => true,
                'http_code' => 200,
                'body'      => json_encode(['result' => $result])
            ];
        };
    }

    /**
     * @return array<int, string> Wert => Beschriftung der Auswahl „Übertragen nach“
     */
    private function options(int $instanceId): array
    {
        $presentation = IPS_GetVariablePresentation(IPS_GetObjectIDByIdent('TransferTarget', $instanceId));
        $options = json_decode($presentation['OPTIONS'], true, 512, JSON_THROW_ON_ERROR);

        return array_column($options, 'Caption', 'Value');
    }

    private function tileState(int $instanceId): array
    {
        $tile = IPS\InstanceManager::getInstanceInterface($instanceId)->GetVisualizationTile();
        $this->assertSame(1, preg_match('/renderState\((\{.*\})\);/', $tile, $match));

        return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private function lastCall(string $command): array
    {
        $calls = array_values(array_filter($this->httpCalls(), static function (array $call) use ($command): bool {
            return $call['command'] === $command;
        }));
        $this->assertNotEmpty($calls, 'No call of ' . $command);

        return $calls[count($calls) - 1]['args'];
    }
}
