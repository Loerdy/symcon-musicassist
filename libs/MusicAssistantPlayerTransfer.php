<?php
declare(strict_types=1);

// Übertragen der Wiedergabe auf eine andere Player-Instanz derselben Connection; Konstanten liegen in der Klasse.
trait MusicAssistantPlayerTransfer
{
    // Die Auswahl enthält die übrigen Player derselben Connection; 0 ist der Ruhewert ohne Aktion.
    private function maintainTransferVariable(): void
    {
        $showTransfer = $this->ReadPropertyBoolean('ShowTransfer');
        $options = [['Value' => 0, 'Caption' => $this->Translate('Select player')]];
        if ($showTransfer) {
            foreach ($this->transferTargetOptions() as $instanceId => $name) {
                $options[] = ['Value' => $instanceId, 'Caption' => $name];
            }
        }
        $this->MaintainVariable(
            'TransferTarget',
            $this->Translate('Transfer playback to'),
            VARIABLETYPE_INTEGER,
            [
                'PRESENTATION' => VARIABLE_PRESENTATION_ENUMERATION,
                'ICON'         => 'arrow-right-arrow-left',
                'OPTIONS'      => json_encode($options, JSON_THROW_ON_ERROR)
            ],
            57,
            $showTransfer
        );
        if ($showTransfer) {
            $this->EnableAction('TransferTarget');
        }
    }

    private function refreshTransferTargets(): void
    {
        if ($this->ReadPropertyBoolean('ShowTransfer') && @$this->GetIDForIdent('TransferTarget') > 0) {
            $this->maintainTransferVariable();
        }
    }

    private function transferPlaybackTo(int $targetInstanceId): void
    {
        try {
            $targetPlayerId = $this->transferTargetPlayerId($targetInstanceId);
        } catch (Throwable $e) {
            // Ein gelöschtes oder umgehängtes Ziel verschwindet beim nächsten Aufbau aus der Auswahl.
            $this->refreshTransferTargets();
            throw $e;
        }
        $sourceQueueId = $this->getQueueIdForPlayer();
        $targetQueue = $this->sendApiRequest('player_queues/get_active_queue', ['player_id' => $targetPlayerId]);
        $targetQueueId = is_array($targetQueue) && is_string($targetQueue['queue_id'] ?? null)
            ? trim($targetQueue['queue_id'])
            : '';
        if ($targetQueueId === '') {
            throw new Exception(sprintf($this->Translate('No valid active queue found for PlayerID=%s'), $targetPlayerId));
        }
        if ($targetQueueId === $sourceQueueId) {
            throw new Exception($this->Translate('Source and target play the same queue.'));
        }
        $this->announceTransferToTarget($targetInstanceId, true);
        try {
            // Ohne auto_play spielt das Ziel nur weiter, wenn die Quelle gerade spielte (dokumentiertes Standardverhalten).
            $this->sendApiRequest('player_queues/transfer', [
                'source_queue_id' => $sourceQueueId,
                'target_queue_id' => $targetQueueId
            ]);
        } catch (Throwable $e) {
            $this->announceTransferToTarget($targetInstanceId, false);
            throw $e;
        }
        $this->SendDebug('Transfer', 'Wiedergabe an Instanz #' . $targetInstanceId . ' übertragen', 0);
    }

    // Optional: schlägt die Ankündigung fehl, zeigt das Ziel den Titel wie bisher erst bei „playing“.
    private function announceTransferToTarget(int $targetInstanceId, bool $expected): void
    {
        try {
            @MASS_ExpectTransfer($targetInstanceId, $expected);
        } catch (Throwable $e) {
            $this->SendDebug('Transfer', 'Ziel #' . $targetInstanceId . ' konnte nicht vorbereitet werden: ' . $e->getMessage(), 0);
        }
    }

    private function transferTargetPlayerId(int $targetInstanceId): string
    {
        if ($targetInstanceId === $this->InstanceID) {
            throw new InvalidArgumentException($this->Translate('The transfer target is this player itself.'));
        }
        if (!in_array($targetInstanceId, $this->transferSiblingInstanceIds(), true)) {
            throw new InvalidArgumentException(
                $this->Translate('The transfer target is not a Music Assistant player of the same connection.')
            );
        }
        $targetPlayerId = trim((string)IPS_GetProperty($targetInstanceId, 'PlayerID'));
        if ($targetPlayerId === '' || $targetPlayerId === trim($this->ReadPropertyString('PlayerID'))) {
            throw new InvalidArgumentException($this->Translate('The transfer target has no own Music Assistant player.'));
        }
        return $targetPlayerId;
    }

    /**
     * Beim Laden oder Aktualisieren der Library ist die Schnittstelle anderer Player ggf. noch nicht verfügbar;
     * die Auswahl nutzt deshalb nur Instanzliste, Verbindung und Name, nicht deren Eigenschaften.
     *
     * @return array<int, string> Instanz-ID => Instanzname, nach Namen sortiert
     */
    private function transferTargetOptions(): array
    {
        $options = [];
        foreach ($this->transferSiblingInstanceIds() as $instanceId) {
            $options[$instanceId] = IPS_GetName($instanceId);
        }
        uasort($options, 'strnatcasecmp');
        return $options;
    }

    /**
     * @return int[] Übrige Player-Instanzen, die mit derselben Connection verbunden sind
     */
    private function transferSiblingInstanceIds(): array
    {
        $connectionId = (int)(IPS_GetInstance($this->InstanceID)['ConnectionID'] ?? 0);
        if ($connectionId === 0) {
            return [];
        }
        $siblings = [];
        foreach (IPS_GetInstanceListByModuleID(self::PLAYER_MODULE_ID) as $instanceId) {
            if ($instanceId !== $this->InstanceID
                && IPS_InstanceExists($instanceId)
                && (int)(IPS_GetInstance($instanceId)['ConnectionID'] ?? 0) === $connectionId) {
                $siblings[] = $instanceId;
            }
        }
        return $siblings;
    }
}
