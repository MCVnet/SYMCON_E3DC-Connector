<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/FarmRscp.php';

class E3DCRscpSplitter extends IPSModule
{
    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyString('Mode', 'single');
        $this->RegisterPropertyString('Host', '');
        $this->RegisterPropertyString('Peer', '');
        $this->RegisterPropertyString('User', 'local.user');
        $this->RegisterPropertyString('Password', '');
        $this->RegisterPropertyString('Key', '');
        $this->RegisterPropertyString('MasterUser', '');
        $this->RegisterPropertyString('MasterPassword', '');
        $this->RegisterPropertyInteger('DevicePort', 5033);
        $this->RegisterPropertyInteger('FarmPort', 5034);
        $this->RegisterPropertyInteger('Interval', 15);
        $this->RegisterTimer('Poll', 0, 'if (IPS_InstanceExists($_IPS["TARGET"])) { E3DCS_Poll($_IPS["TARGET"]); }');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetBuffer('Inventory', '{}');
        $this->publish(['samples' => [], 'status' => 'Warte auf RSCP-Messwerte.']);
        $ready = $this->ReadPropertyBoolean('Active') && $this->endpoints() !== []
            && $this->ReadPropertyString('User') !== '' && $this->ReadPropertyString('Password') !== ''
            && $this->ReadPropertyString('Key') !== '';
        $this->SetTimerInterval('Poll', $ready ? max(5, $this->ReadPropertyInteger('Interval')) * 1000 : 0);
        $this->SetStatus($ready ? IS_ACTIVE : IS_INACTIVE);
    }

    // Only public device metadata and readings enter the Symcon data flow.
    private function endpoints(): array
    {
        $host = trim($this->ReadPropertyString('Host'));
        $peer = trim($this->ReadPropertyString('Peer'));
        if (!filter_var($host, FILTER_VALIDATE_IP)) {
            return [];
        }
        $user = $this->ReadPropertyString('User');
        $password = $this->ReadPropertyString('Password');
        $port = $this->ReadPropertyInteger('DevicePort');
        if ($this->ReadPropertyString('Mode') !== 'farm') {
            return ['main' => [$host, $port, $user, $password]];
        }
        $devices = ['farm' => [$host, $this->ReadPropertyInteger('FarmPort'), $user, $password]];
        $masterUser = $this->ReadPropertyString('MasterUser');
        $masterPassword = $this->ReadPropertyString('MasterPassword');
        if ($masterUser !== '' && $masterPassword !== '') {
            $devices['main'] = [$host, $port, $masterUser, $masterPassword];
        }
        if ($peer !== $host && filter_var($peer, FILTER_VALIDATE_IP)) {
            $devices['peer'] = [$peer, $port, $user, $password];
        }
        return $devices;
    }

    public function ForwardData($JSONString)
    {
        $request = json_decode($JSONString, true);
        if (($request['DataID'] ?? '') !== '{52F4A911-7B99-46ED-B7EF-24E203F91619}') {
            return '';
        }
        return json_encode([
            'targets' => array_keys($this->endpoints()),
            'inventory' => json_decode($this->GetBuffer('Inventory'), true) ?? [],
            'snapshot' => json_decode($this->GetBuffer('Snapshot'), true) ?? []
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function Poll(): void
    {
        if (IPS_GetInstance($this->InstanceID)['InstanceStatus'] !== IS_ACTIVE) {
            return;
        }
        $lock = 'E3DCS.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 100)) {
            return;
        }
        try {
            $client = new \E3DCConnector\FarmRscp($this->ReadPropertyString('Key'));
            $endpoints = $this->endpoints();
            $samples = [];
            foreach ($endpoints as $target => $endpoint) {
                try {
                    $sample = $client->readLiveValues(...$endpoint);
                    if ($sample !== []) {
                        $samples[$target] = $sample;
                    }
                } catch (RuntimeException $error) {
                    $this->SendDebug('RSCP ' . $target, $error->getMessage(), 0);
                }
            }

            // Query each configured accessory at most once, even with multiple subscribers.
            $accessories = [];
            foreach (IPS_GetInstanceListByModuleID('{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}') as $id) {
                if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID) {
                    continue;
                }
                $kind = IPS_GetProperty($id, 'Kind');
                $target = IPS_GetProperty($id, 'Target');
                $index = IPS_GetProperty($id, 'Index');
                if (!in_array($kind, ['PM', 'WB'], true) || !isset($endpoints[$target]) || $index < 0 || $index > 254) {
                    continue;
                }
                $key = $target . ':' . $kind . ':' . $index;
                if (array_key_exists($key, $accessories)) {
                    continue;
                }
                $accessories[$key] = [];
                try {
                    $accessories[$key] = $client->readDetails(...[...$endpoints[$target], $kind, $index]);
                } catch (RuntimeException $error) {
                    $this->SendDebug('RSCP Zubehör ' . $key, $error->getMessage(), 0);
                }
            }
            $this->publish(['samples' => $samples, 'accessories' => $accessories,
                'status' => $samples === [] ? 'Keine RSCP-Livewerte empfangen.' : 'Live-Abfrage abgeschlossen.']);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Invoked explicitly by the user. Regular polling uses configured subscriptions. */
    public function ScanAccessories(): string
    {
        if (IPS_GetInstance($this->InstanceID)['InstanceStatus'] !== IS_ACTIVE) {
            return 'Zuerst den RSCP-Splitter einrichten und aktivieren.';
        }
        $lock = 'E3DCS.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return 'Eine RSCP-Abfrage läuft bereits. Bitte erneut versuchen.';
        }
        try {
            $client = new \E3DCConnector\FarmRscp($this->ReadPropertyString('Key'));
            $inventory = [];
            foreach ($this->endpoints() as $target => $endpoint) {
                $result = $client->readAccessoryInventory(...$endpoint);
                $inventory[$target] = array_values(array_filter($result['entries'],
                    static fn (array $row): bool => in_array($row[0] ?? '', ['PM', 'WB'], true)));
                if ($result['warning'] !== '') {
                    $this->SendDebug('Zubehörsuche ' . $target, $result['warning'], 0);
                }
            }
            $this->SetBuffer('Inventory', json_encode($inventory, JSON_THROW_ON_ERROR));
            return 'Zubehörsuche abgeschlossen. Den Konfigurator zur Aktualisierung erneut öffnen.';
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function publish(array $snapshot): void
    {
        $this->SetBuffer('Snapshot', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->SendDataToChildren(json_encode(['DataID' => '{1FE755F3-0303-4986-A350-855E2C2B7712}', 'Snapshot' => $snapshot],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
