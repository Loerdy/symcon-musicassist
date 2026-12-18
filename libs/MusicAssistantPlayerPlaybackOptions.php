<?php
declare(strict_types=1);

// Sleep-Timer sowie Crossfade und Autoplay der Queue im MusicAssistantPlayer; Konstanten liegen in der Klasse.
trait MusicAssistantPlayerPlaybackOptions
{
    private function maintainPlaybackOptionVariables(): void
    {
        $showSleepTimer = $this->ReadPropertyBoolean('ShowSleepTimer');
        $options = [];
        foreach ($this->sleepTimerOptions() as $value => $caption) {
            $options[] = ['Value' => $value, 'Caption' => $caption];
        }
        $this->MaintainVariable(
            'SleepTimer',
            $this->Translate('Sleep timer'),
            VARIABLETYPE_INTEGER,
            [
                'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                'ICON'         => 'moon',
                'OPTIONS'      => json_encode($options, JSON_THROW_ON_ERROR)
            ],
            100,
            $showSleepTimer
        );
        $this->MaintainVariable(
            'SleepTimerEnd',
            $this->Translate('Sleep timer ends'),
            VARIABLETYPE_STRING,
            [
                'PRESENTATION' => VARIABLE_PRESENTATION_VALUE_PRESENTATION,
                'ICON'         => 'clock'
            ],
            105,
            $showSleepTimer
        );
        if ($showSleepTimer) {
            $this->EnableAction('SleepTimer');
            if ((string)$this->GetValue('SleepTimerEnd') === '') {
                $this->SetValue('SleepTimerEnd', '-');
            }
        } else {
            $this->SetTimerInterval('SleepTimerExpired', 0);
        }

        $showQueueOptions = $this->ReadPropertyBoolean('ShowQueueOptions');
        $this->MaintainVariable(
            'Crossfade',
            $this->Translate('Crossfade'),
            VARIABLETYPE_BOOLEAN,
            ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH, 'USE_ICON_FALSE' => false, 'ICON_TRUE' => 'wave-square'],
            55,
            $showQueueOptions
        );
        $this->MaintainVariable(
            'Autoplay',
            $this->Translate('Autoplay'),
            VARIABLETYPE_BOOLEAN,
            ['PRESENTATION' => VARIABLE_PRESENTATION_SWITCH, 'USE_ICON_FALSE' => false, 'ICON_TRUE' => 'infinity'],
            56,
            $showQueueOptions
        );
        if ($showQueueOptions) {
            $this->EnableAction('Crossfade');
            $this->EnableAction('Autoplay');
        }
    }

    // Holt beim Einschalten den aktuellen Zustand; danach folgen die Werte den Ereignissen der Connection.
    private function refreshPlaybackOptions(): void
    {
        $showSleepTimer = $this->ReadPropertyBoolean('ShowSleepTimer');
        $showQueueOptions = $this->ReadPropertyBoolean('ShowQueueOptions');
        if ((!$showSleepTimer && !$showQueueOptions)
            || IPS_GetKernelRunlevel() !== KR_READY
            || trim($this->ReadPropertyString('PlayerID')) === ''
            || !$this->HasActiveParent()) {
            return;
        }
        if ($showSleepTimer) {
            try {
                $expiresAt = $this->sendApiRequest('players/sleep_timer/get', ['player_id' => $this->playerId()]);
                $this->updateSleepTimerState($expiresAt);
            } catch (Throwable $e) {
                $this->SendDebug('Sleep timer', 'Zustand konnte nicht gelesen werden: ' . $e->getMessage(), 0);
            }
        }
        if ($showQueueOptions) {
            try {
                $this->updateQueueOptionStates($this->getActiveQueueForPlayer());
            } catch (Throwable $e) {
                $this->SendDebug('Queue options', 'Zustand konnte nicht gelesen werden: ' . $e->getMessage(), 0);
            }
        }
    }

    /**
     * @return array<int, string> Auswahlwert => Beschriftung für Variable und Kachel
     */
    private function sleepTimerOptions(): array
    {
        $options = [
            0                             => $this->Translate('Off'),
            self::SLEEP_TIMER_END_OF_ITEM => $this->Translate('End of track')
        ];
        foreach (self::SLEEP_TIMER_MINUTES as $minutes) {
            $options[$minutes] = sprintf($this->Translate('%d min'), $minutes);
        }
        return $options;
    }

    private function requestSleepTimer(int $minutes): void
    {
        if (!array_key_exists($minutes, $this->sleepTimerOptions())) {
            throw new InvalidArgumentException($this->Translate('Invalid sleep timer duration.'));
        }
        if ($minutes === 0) {
            $this->sendApiRequest('players/sleep_timer/clear', ['player_id' => $this->playerId()]);
            $this->updateSleepTimerState(null, '');
            return;
        }
        if ($minutes === self::SLEEP_TIMER_END_OF_ITEM) {
            // Der Modus end_of_item ist ab Music Assistant 2.11 dokumentiert; die Antwort ist eine Schätzung oder null.
            $expiresAt = $this->sendApiRequest('players/sleep_timer/set', ['player_id' => $this->playerId(), 'mode' => 'end_of_item']);
            $this->SetValue('SleepTimer', self::SLEEP_TIMER_END_OF_ITEM);
            $this->updateSleepTimerState($expiresAt, 'end_of_item');
            return;
        }
        $seconds = $minutes * 60;
        $expiresAt = $this->sendApiRequest('players/sleep_timer/set', ['player_id' => $this->playerId(), 'seconds' => $seconds]);
        $this->SetBuffer('SleepTimerMode', 'duration');
        $this->SetValue('SleepTimer', $minutes);
        // Die Antwort ist laut Doku eine Zahl; ohne verwertbaren Zeitpunkt wird das Ende aus der Dauer berechnet.
        $this->updateSleepTimerState($this->sleepTimerTimestamp($expiresAt) ?? (float)(time() + $seconds));
    }

    // Music Assistant meldet den Ablauf nicht per Ereignis; der Timer liest danach den Zustand erneut.
    private function processSleepTimerExpiry(): void
    {
        $this->SetTimerInterval('SleepTimerExpired', 0);
        $expiresAt = null;
        try {
            if ($this->HasActiveParent() && trim($this->ReadPropertyString('PlayerID')) !== '') {
                $expiresAt = $this->sendApiRequest('players/sleep_timer/get', ['player_id' => $this->playerId()]);
            }
        } catch (Throwable $e) {
            $this->SendDebug('Sleep timer', 'Zustand nach Ablauf konnte nicht gelesen werden: ' . $e->getMessage(), 0);
        }
        $this->updateSleepTimerState($expiresAt);
        $this->updateVisualization();
    }

    private function requestQueueOption(string $ident, bool $enabled): void
    {
        $command = $ident === 'Crossfade' ? 'player_queues/crossfade' : 'player_queues/autoplay';
        $field = $ident === 'Crossfade' ? 'crossfade_enabled' : 'autoplay_enabled';
        $this->sendApiRequest($command, ['queue_id' => $this->getQueueIdForPlayer(), $field => $enabled]);
        $this->SetValue($ident, $enabled);
    }

    /**
     * @param string|null $mode Modus aus Music Assistant; null lässt den zuletzt bekannten Modus unverändert.
     */
    private function updateSleepTimerState($expiresAt, ?string $mode = null): void
    {
        if ($mode !== null) {
            $this->SetBuffer('SleepTimerMode', $mode);
        }
        if (@$this->GetIDForIdent('SleepTimer') <= 0 || @$this->GetIDForIdent('SleepTimerEnd') <= 0) {
            $this->SetTimerInterval('SleepTimerExpired', 0);
            return;
        }
        $timestamp = $this->sleepTimerTimestamp($expiresAt);
        // Am Titel- oder Kapitelende ist der Zeitpunkt nur geschätzt und fehlt während einer Pause; der Timer
        // bleibt aktiv, bis Music Assistant den Modus zurücksetzt. Ein eigener Ablauf-Timer wäre hier unzuverlässig.
        if (in_array($this->GetBuffer('SleepTimerMode'), ['end_of_item', 'end_of_chapter'], true)) {
            $this->SetTimerInterval('SleepTimerExpired', 0);
            if ((int)$this->GetValue('SleepTimer') !== self::SLEEP_TIMER_END_OF_ITEM) {
                $this->SetValue('SleepTimer', self::SLEEP_TIMER_END_OF_ITEM);
            }
            $end = $timestamp !== null && $timestamp > time()
                ? sprintf($this->Translate('approx. %s'), sprintf($this->Translate("%s o'clock"), date('H:i:s', (int)round($timestamp))))
                : '-';
            if ((string)$this->GetValue('SleepTimerEnd') !== $end) {
                $this->SetValue('SleepTimerEnd', $end);
            }
            $this->SendDebug('Sleep timer', 'Aktiv bis zum Ende des Titels bzw. Kapitels', 0);
            return;
        }
        if ($timestamp === null || $timestamp <= time()) {
            $this->SetTimerInterval('SleepTimerExpired', 0);
            if ((int)$this->GetValue('SleepTimer') !== 0) {
                $this->SetValue('SleepTimer', 0);
            }
            if ((string)$this->GetValue('SleepTimerEnd') !== '-') {
                $this->SetValue('SleepTimerEnd', '-');
            }
            return;
        }
        // Ein außerhalb von IP-Symcon gesetzter Timer erhält die nächstgrößere Stufe; das Ende bleibt exakt.
        // Die Toleranz von einer Minute fängt Sekundenbruchteile und ein Ereignis ab, das vor dem Speichern
        // der eigenen Auswahl eintrifft; ein gerade gesetzter 15-Minuten-Timer bleibt so bei 15.
        if (!in_array((int)$this->GetValue('SleepTimer'), self::SLEEP_TIMER_MINUTES, true)) {
            $remaining = ($timestamp - time()) / 60 - 1;
            $step = self::SLEEP_TIMER_MINUTES[count(self::SLEEP_TIMER_MINUTES) - 1];
            foreach (self::SLEEP_TIMER_MINUTES as $minutes) {
                if ($minutes >= $remaining) {
                    $step = $minutes;
                    break;
                }
            }
            $this->SetValue('SleepTimer', $step);
        }
        // Eine Sekunde Reserve, damit Music Assistant den Timer beim erneuten Lesen bereits beendet hat.
        $this->SetTimerInterval('SleepTimerExpired', (int)ceil(($timestamp - time()) * 1000) + 1000);
        // Die Sekunden machen sichtbar, dass der Timer nicht zur vollen Minute endet.
        $end = sprintf($this->Translate("%s o'clock"), date('H:i:s', (int)round($timestamp)));
        if ((string)$this->GetValue('SleepTimerEnd') !== $end) {
            $this->SetValue('SleepTimerEnd', $end);
        }
        $this->SendDebug('Sleep timer', 'Aktiv bis ' . $end, 0);
    }

    private function updateQueueOptionStates(array $data): void
    {
        foreach (['Crossfade' => 'crossfade_enabled', 'Autoplay' => 'autoplay_enabled'] as $ident => $field) {
            if (!array_key_exists($field, $data) || !is_bool($data[$field]) || @$this->GetIDForIdent($ident) <= 0) {
                continue;
            }
            if ((bool)$this->GetValue($ident) !== $data[$field]) {
                $this->SetValue($ident, $data[$field]);
                $this->SendDebug($ident, 'Queue-State -> ' . ($data[$field] ? 'Ein' : 'Aus'), 0);
            }
        }
    }

    private function sleepTimerTimestamp($value): ?float
    {
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $timestamp = (float)$value;
        // Ein Zeitstempel in Millisekunden wird erkannt, da Sekundenwerte erst im Jahr 5138 diese Größe erreichen.
        if ($timestamp > 1.0e11) {
            $timestamp /= 1000;
        }
        return $timestamp > 0 ? $timestamp : null;
    }
}
