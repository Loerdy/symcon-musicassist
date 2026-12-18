<?php

declare(strict_types=1);

include_once __DIR__ . '/MusicAssistantTestCase.php';

class MusicAssistantPlayerPlaybackOptionsTest extends MusicAssistantTestCase
{
    private const PLAYER_ID = 'player-1';
    private const QUEUE_ID = 'queue-1';

    public function testOptionVariablesExistOnlyWhenEnabled(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer([]);

        foreach (['SleepTimer', 'SleepTimerEnd', 'Crossfade', 'Autoplay'] as $ident) {
            $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $playerInstanceId), $ident);
        }

        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true, 'ShowQueueOptions' => true]);

        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));
        $this->assertFalse($this->value($playerInstanceId, 'Crossfade'));
        $this->assertFalse($this->value($playerInstanceId, 'Autoplay'));
    }

    public function testSleepTimerSendsSecondsAndShowsEnd(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $expiresAt = time() + 1800;
        $this->simulateHttpResult('players/sleep_timer/set', $expiresAt);

        IPS_RequestAction($playerInstanceId, 'SleepTimer', 30);

        $this->assertSame(
            [['command' => 'players/sleep_timer/set', 'args' => ['player_id' => self::PLAYER_ID, 'seconds' => 1800]]],
            $this->httpCalls()
        );
        $this->assertSame(30, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame($this->expectedEnd($expiresAt), $this->value($playerInstanceId, 'SleepTimerEnd'));
    }

    public function testSleepTimerOffClearsTimer(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->simulateHttpResult('players/sleep_timer/set', time() + 900);
        IPS_RequestAction($playerInstanceId, 'SleepTimer', 15);
        $this->clearHttpCalls();
        $this->simulateHttpResult('players/sleep_timer/clear', null);

        IPS_RequestAction($playerInstanceId, 'SleepTimer', 0);

        $this->assertSame(
            [['command' => 'players/sleep_timer/clear', 'args' => ['player_id' => self::PLAYER_ID]]],
            $this->httpCalls()
        );
        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));
    }

    public function testSleepTimerSchedulesExpiryCheck(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->simulateHttpResult('players/sleep_timer/set', time() + 900);

        IPS_RequestAction($playerInstanceId, 'SleepTimer', 15);

        $interval = $this->timerInterval($playerInstanceId, 'SleepTimerExpired');
        $this->assertGreaterThanOrEqual(900000, $interval);
        $this->assertLessThanOrEqual(901000, $interval);

        $this->simulateHttpResult('players/sleep_timer/clear', null);
        IPS_RequestAction($playerInstanceId, 'SleepTimer', 0);

        $this->assertSame(0, $this->timerInterval($playerInstanceId, 'SleepTimerExpired'));
    }

    public function testExpiryResetsSelectionAndEnd(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->simulateHttpResult('players/sleep_timer/set', time() + 900);
        IPS_RequestAction($playerInstanceId, 'SleepTimer', 15);
        $this->clearHttpCalls();
        $this->simulateHttpResult('players/sleep_timer/get', null);

        IPS_RequestAction($playerInstanceId, 'SleepTimerExpired', 0);

        $this->assertSame(
            [['command' => 'players/sleep_timer/get', 'args' => ['player_id' => self::PLAYER_ID]]],
            $this->httpCalls()
        );
        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));
        $this->assertSame(0, $this->timerInterval($playerInstanceId, 'SleepTimerExpired'));
    }

    public function testExpiryKeepsTimerExtendedInMusicAssistant(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->simulateHttpResult('players/sleep_timer/set', time() + 900);
        IPS_RequestAction($playerInstanceId, 'SleepTimer', 15);
        $expiresAt = time() + 30 * 60;
        $this->simulateHttpResult('players/sleep_timer/get', (float)$expiresAt);

        IPS_RequestAction($playerInstanceId, 'SleepTimerExpired', 0);

        $this->assertSame(15, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame($this->expectedEnd($expiresAt), $this->value($playerInstanceId, 'SleepTimerEnd'));
        $this->assertGreaterThan(900000, $this->timerInterval($playerInstanceId, 'SleepTimerExpired'));
    }

    public function testExpiryResetsEvenIfStateCannotBeRead(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->simulateHttpResult('players/sleep_timer/set', time() + 900);
        IPS_RequestAction($playerInstanceId, 'SleepTimer', 15);
        $this->simulateHttpFailure('players/sleep_timer/get');

        IPS_RequestAction($playerInstanceId, 'SleepTimerExpired', 0);

        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));
        $this->assertSame(0, $this->timerInterval($playerInstanceId, 'SleepTimerExpired'));
    }

    public function testUnknownSleepTimerDurationSendsNoCommand(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);

        // 1 steht seit Music Assistant 2.11 für „Ende des Titels“ (die frühere 1-Minuten-Teststufe war nie veröffentlicht).
        foreach ([20, 2, -1] as $minutes) {
            IPS_RequestAction($playerInstanceId, 'SleepTimer', $minutes);
        }

        $this->assertSame([], $this->httpCalls());
        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
    }

    public function testFailedSleepTimerKeepsState(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->simulateHttpFailure('players/sleep_timer/set');

        IPS_RequestAction($playerInstanceId, 'SleepTimer', 30);

        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));
    }

    public function testPlayerEventShowsExternalTimerAndItsEnd(): void
    {
        [$connectionId, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        // Ein in der Music-Assistant-App gesetzter Timer mit 50 Minuten Restzeit.
        $expiresAt = time() + 50 * 60;

        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => (float)$expiresAt]);

        $this->assertSame(60, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame($this->expectedEnd($expiresAt), $this->value($playerInstanceId, 'SleepTimerEnd'));

        $this->sendPlayerUpdated($connectionId, ['volume_level' => 20]);
        $this->assertSame(60, $this->value($playerInstanceId, 'SleepTimer'));

        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => null]);

        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));
    }

    public function testEndOfTrackSendsModeAndShowsEstimatedEnd(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $expiresAt = time() + 200;
        $this->simulateHttpResult('players/sleep_timer/set', (float)$expiresAt);

        IPS_RequestAction($playerInstanceId, 'SleepTimer', 1);

        $this->assertSame(
            [['command' => 'players/sleep_timer/set', 'args' => ['player_id' => self::PLAYER_ID, 'mode' => 'end_of_item']]],
            $this->httpCalls()
        );
        $this->assertSame(1, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('approx. ' . $this->expectedEnd($expiresAt), $this->value($playerInstanceId, 'SleepTimerEnd'));
        // Das Ende ist nur geschätzt; Music Assistant beendet den Timer selbst und meldet das per Ereignis.
        $this->assertSame(0, $this->timerInterval($playerInstanceId, 'SleepTimerExpired'));
    }

    public function testEndOfTrackStaysActiveWhilePausedAndWhenRefreshed(): void
    {
        [$connectionId, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);

        // Während einer Pause meldet Music Assistant keinen Zeitpunkt, der Timer bleibt aber aktiv.
        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => null, 'sleep_timer_mode' => 'end_of_item']);

        $this->assertSame(1, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));

        // Auch ein erneutes Lesen über sleep_timer/get (ohne Modus) setzt den Timer nicht zurück.
        $this->simulateHttpResult('players/sleep_timer/get', null);
        IPS_RequestAction($playerInstanceId, 'SleepTimerExpired', 0);

        $this->assertSame(1, $this->value($playerInstanceId, 'SleepTimer'));

        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => null, 'sleep_timer_mode' => null]);

        $this->assertSame(0, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame('-', $this->value($playerInstanceId, 'SleepTimerEnd'));
    }

    public function testDurationAfterEndOfTrackGetsMatchingStep(): void
    {
        [$connectionId, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => null, 'sleep_timer_mode' => 'end_of_item']);
        $expiresAt = time() + 25 * 60;

        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => (float)$expiresAt, 'sleep_timer_mode' => 'duration']);

        $this->assertSame(30, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame($this->expectedEnd($expiresAt), $this->value($playerInstanceId, 'SleepTimerEnd'));
        $this->assertGreaterThan(0, $this->timerInterval($playerInstanceId, 'SleepTimerExpired'));
    }

    public function testEventBeforeOwnSelectionKeepsChosenStep(): void
    {
        [$connectionId, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        // Music Assistant meldet das Ende mit Sekundenbruchteilen, bevor die eigene Auswahl gespeichert ist.
        $expiresAt = time() + 15 * 60 + 0.4;

        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => $expiresAt]);

        $this->assertSame(15, $this->value($playerInstanceId, 'SleepTimer'));
    }

    public function testMillisecondTimestampIsRecognized(): void
    {
        [$connectionId, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $expiresAt = time() + 10 * 60;

        $this->sendPlayerUpdated($connectionId, ['sleep_timer_expires_at' => $expiresAt * 1000]);

        $this->assertSame(15, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame($this->expectedEnd($expiresAt), $this->value($playerInstanceId, 'SleepTimerEnd'));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function queueOptionProvider(): array
    {
        return [
            'crossfade' => ['Crossfade', 'player_queues/crossfade', 'crossfade_enabled'],
            'autoplay'  => ['Autoplay', 'player_queues/autoplay', 'autoplay_enabled']
        ];
    }

    /**
     * @dataProvider queueOptionProvider
     */
    public function testQueueOptionSendsCommandForActiveQueue(string $ident, string $command, string $field): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowQueueOptions' => true]);
        $this->simulateHttpResult('player_queues/get_active_queue', ['queue_id' => self::QUEUE_ID]);
        $this->simulateHttpResult($command, null);

        IPS_RequestAction($playerInstanceId, $ident, true);

        $this->assertSame(['queue_id' => self::QUEUE_ID, $field => true], $this->lastCall($command)['args']);
        $this->assertTrue($this->value($playerInstanceId, $ident));
    }

    /**
     * @dataProvider queueOptionProvider
     */
    public function testFailedQueueOptionKeepsVariable(string $ident, string $command, string $field): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowQueueOptions' => true]);
        $this->simulateHttpResult('player_queues/get_active_queue', ['queue_id' => self::QUEUE_ID]);
        $this->simulateHttpFailure($command);

        IPS_RequestAction($playerInstanceId, $ident, true);

        $this->assertFalse($this->value($playerInstanceId, $ident));
    }

    public function testQueueEventUpdatesCrossfadeAndAutoplay(): void
    {
        [$connectionId, $playerInstanceId] = $this->createActivePlayer(['ShowQueueOptions' => true]);
        $this->answerActiveQueue($connectionId);

        $this->sendQueueUpdated($connectionId, ['crossfade_enabled' => true, 'autoplay_enabled' => true]);

        $this->assertTrue($this->value($playerInstanceId, 'Crossfade'));
        $this->assertTrue($this->value($playerInstanceId, 'Autoplay'));

        $this->sendQueueUpdated($connectionId, ['autoplay_enabled' => false]);

        $this->assertTrue($this->value($playerInstanceId, 'Crossfade'));
        $this->assertFalse($this->value($playerInstanceId, 'Autoplay'));
    }

    public function testEnablingOptionsReadsCurrentState(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer([]);
        $expiresAt = time() + 25 * 60;
        $this->simulateHttpResult('players/sleep_timer/get', (float)$expiresAt);
        $this->simulateHttpResult('player_queues/get_active_queue', [
            'queue_id'          => self::QUEUE_ID,
            'crossfade_enabled' => true,
            'autoplay_enabled'  => false
        ]);

        IPS_SetProperty($playerInstanceId, 'ShowSleepTimer', true);
        IPS_SetProperty($playerInstanceId, 'ShowQueueOptions', true);
        IPS_ApplyChanges($playerInstanceId);

        $this->assertSame(30, $this->value($playerInstanceId, 'SleepTimer'));
        $this->assertSame($this->expectedEnd($expiresAt), $this->value($playerInstanceId, 'SleepTimerEnd'));
        $this->assertTrue($this->value($playerInstanceId, 'Crossfade'));
        $this->assertFalse($this->value($playerInstanceId, 'Autoplay'));
    }

    public function testDisablingOptionsRemovesVariables(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true, 'ShowQueueOptions' => true]);

        IPS_SetProperty($playerInstanceId, 'ShowSleepTimer', false);
        IPS_SetProperty($playerInstanceId, 'ShowQueueOptions', false);
        IPS_ApplyChanges($playerInstanceId);

        foreach (['SleepTimer', 'SleepTimerEnd', 'Crossfade', 'Autoplay'] as $ident) {
            $this->assertFalse(@IPS_GetObjectIDByIdent($ident, $playerInstanceId), $ident);
        }
    }

    public function testDisablingSleepTimerStopsExpiryCheck(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);
        $this->simulateHttpResult('players/sleep_timer/set', time() + 900);
        IPS_RequestAction($playerInstanceId, 'SleepTimer', 15);

        IPS_SetProperty($playerInstanceId, 'ShowSleepTimer', false);
        IPS_ApplyChanges($playerInstanceId);

        $this->assertSame(0, $this->timerInterval($playerInstanceId, 'SleepTimerExpired'));
    }

    public function testTileHidesOptionsWhenDisabled(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer([]);

        $state = $this->tileState($playerInstanceId);

        $this->assertFalse($state['showSleepTimer']);
        $this->assertSame([], $state['sleepTimerOptions']);
        $this->assertSame('', $state['sleepTimerEnd']);
        $this->assertFalse($state['showQueueOptions']);
        $this->assertFalse($state['crossfade']);
        $this->assertFalse($state['autoplay']);
    }

    public function testTileShowsSleepTimerAndQueueOptions(): void
    {
        [$connectionId, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true, 'ShowQueueOptions' => true]);
        $expiresAt = time() + 900;
        $this->simulateHttpResult('players/sleep_timer/set', $expiresAt);
        IPS_RequestAction($playerInstanceId, 'SleepTimer', 15);
        $this->answerActiveQueue($connectionId);
        $this->sendQueueUpdated($connectionId, ['crossfade_enabled' => true, 'autoplay_enabled' => false]);

        $state = $this->tileState($playerInstanceId);

        $this->assertTrue($state['showSleepTimer']);
        $this->assertSame(15, $state['sleepTimer']);
        $this->assertSame($this->expectedEnd($expiresAt), $state['sleepTimerEnd']);
        $values = array_column($state['sleepTimerOptions'], 'value');
        $this->assertSame([0, 1, 15, 30, 45, 60, 90, 120], $values);
        $this->assertSame('End of track', $state['sleepTimerOptions'][1]['caption']);
        $this->assertTrue($state['showQueueOptions']);
        $this->assertTrue($state['crossfade']);
        $this->assertFalse($state['autoplay']);
    }

    // Die Test-Stubs melden IP-Symcon 5.2; das Vollbild per HTML-SDK (Typ 2) gibt es erst ab 9.1.
    public function testCustomTileUsesPlainHtmlVisualizationBeforeSymcon91(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer([]);
        $this->assertSame(0, IPS_GetInstance($playerInstanceId)['InstanceVisualizationType']);

        [, $playerInstanceId] = $this->createActivePlayer(['EnableCustomTile' => true]);
        $this->assertSame(1, IPS_GetInstance($playerInstanceId)['InstanceVisualizationType']);
    }

    public function testTileStateContainsAlbum(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer([]);
        SetValue(IPS_GetObjectIDByIdent('NowAlbum', $playerInstanceId), 'White Devil Armory');

        $this->assertSame('White Devil Armory', $this->tileState($playerInstanceId)['album']);
    }

    public function testTileStateContainsRatingOnlyWhenEnabled(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowFavorite' => true]);

        $state = $this->tileState($playerInstanceId);

        $this->assertFalse($state['showRating']);
        $this->assertSame(0, $state['rating']);
    }

    public function testTileStateContainsCurrentRating(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowRating' => true]);
        SetValue(IPS_GetObjectIDByIdent('Rating', $playerInstanceId), 2);

        $state = $this->tileState($playerInstanceId);

        $this->assertTrue($state['showRating']);
        $this->assertSame(2, $state['rating']);
    }

    public function testTileShowsNoEndWithoutTimer(): void
    {
        [, $playerInstanceId] = $this->createActivePlayer(['ShowSleepTimer' => true]);

        $state = $this->tileState($playerInstanceId);

        $this->assertTrue($state['showSleepTimer']);
        $this->assertSame(0, $state['sleepTimer']);
        $this->assertSame('', $state['sleepTimerEnd']);
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function createActivePlayer(array $properties): array
    {
        $connectionId = $this->createConnection();
        $playerInstanceId = $this->createPlayer($connectionId, self::PLAYER_ID);
        foreach ($properties as $name => $value) {
            IPS_SetProperty($playerInstanceId, $name, $value);
        }
        IPS_ApplyChanges($playerInstanceId);
        $this->authenticate($connectionId);
        $this->notifyConnectionStatus($connectionId, $playerInstanceId);
        $this->clearHttpCalls();

        return [$connectionId, $playerInstanceId];
    }

    private function answerActiveQueue(int $connectionId): void
    {
        $queueRequest = $this->lastSentMessage($connectionId, 'player_queues/get_active_queue');
        $this->receiveFromServer($connectionId, [
            'message_id' => $queueRequest['message_id'],
            'result'     => [
                'queue_id'     => self::QUEUE_ID,
                'active'       => true,
                'display_name' => 'Wohnzimmer',
                'available'    => true,
                'items'        => 0,
                'state'        => 'idle',
                'current_item' => null
            ]
        ]);
    }

    private function sendPlayerUpdated(int $connectionId, array $data): void
    {
        $this->receiveFromServer($connectionId, [
            'event'     => 'player_updated',
            'object_id' => self::PLAYER_ID,
            'data'      => $data
        ]);
    }

    private function sendQueueUpdated(int $connectionId, array $data): void
    {
        $this->receiveFromServer($connectionId, [
            'event'     => 'queue_updated',
            'object_id' => self::QUEUE_ID,
            'data'      => $data
        ]);
    }

    private function lastCall(string $command): array
    {
        $calls = array_values(array_filter($this->httpCalls(), static function (array $call) use ($command): bool {
            return $call['command'] === $command;
        }));
        $this->assertNotEmpty($calls, 'Kein Aufruf von ' . $command);

        return $calls[count($calls) - 1];
    }

    private function tileState(int $playerInstanceId): array
    {
        $tile = IPS\InstanceManager::getInstanceInterface($playerInstanceId)->GetVisualizationTile();
        $this->assertSame(1, preg_match('/renderState\((\{.*\})\);/', $tile, $match));

        return json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
    }

    private function expectedEnd(int $expiresAt): string
    {
        return date('H:i:s', $expiresAt) . " o'clock";
    }

    private function timerInterval(int $instanceId, string $ident): int
    {
        return IPS\InstanceManager::getInstanceInterface($instanceId)->GetTimerIntervalForTest($ident);
    }

    private function value(int $instanceId, string $ident)
    {
        return GetValue(IPS_GetObjectIDByIdent($ident, $instanceId));
    }
}
