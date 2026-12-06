<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/FarmRscp.php';

class E3DCSplitter extends IPSModule
{
    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyString('Mode', 'auto');
        $this->RegisterPropertyBoolean('UseRscp', true);
        $this->RegisterPropertyString('LanNetwork', '');
        $this->RegisterPropertyInteger('DetailInterval', 300);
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
        $this->RegisterAttributeString('Inventory', '{}');
        $this->RegisterAttributeString('BatteryIdlePeriods', '{}');
        $this->RegisterTimer('Poll', 0, 'if (IPS_InstanceExists($_IPS["TARGET"])) { E3DCS_Poll($_IPS["TARGET"]); }');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetBuffer('Details', '{}');
        $this->SetBuffer('DeviceDetails', '{}');
        $this->SetBuffer('LastDetailRead', '0');
        $this->SetBuffer('DetailRequestSignature', '');
        $this->publish(['samples' => [], 'status' => 'Warte auf RSCP-Messwerte.']);
        $ready = $this->ReadPropertyBoolean('Active') && $this->endpoints() !== []
            && $this->rscpCredentials() !== null;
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
        if ($this->ReadPropertyString('Mode') !== 'farm'
            && !($this->ReadPropertyString('Mode') === 'auto' && $this->hasFarmPeer())) {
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
            'inventory' => $this->inventory(),
            'snapshot' => $this->withBatteryCapacities(json_decode($this->GetBuffer('Snapshot'), true) ?? [])
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public function Poll(): void
    {
        $this->pollMeasurements(false);
    }

    public function RefreshDetails(): void
    {
        $this->pollMeasurements(true);
    }

    private function pollMeasurements(bool $manualDetails): void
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

            $interval = $this->ReadPropertyInteger('DetailInterval');
            $accessories = json_decode($this->GetBuffer('Details'), true) ?? [];
            $deviceDetails = json_decode($this->GetBuffer('DeviceDetails'), true) ?? [];
            if ($manualDetails || $interval > 0) {
                $this->ensureAccessoryInventory($client, $endpoints);
            }
            $requests = $this->accessoryRequests($endpoints);
            $extended = $this->extendedDetailRequests($endpoints);
            $signature = json_encode([array_keys($requests), array_keys($extended)], JSON_THROW_ON_ERROR);
            $requestsChanged = $signature !== $this->GetBuffer('DetailRequestSignature');
            if ($manualDetails || ($interval > 0 && ($requestsChanged
                || time() - (int) $this->GetBuffer('LastDetailRead') >= $interval))) {
                // Newly selected devices are read on the next live tick, without waiting for the detail interval.
                $accessories = [];
                foreach ($requests as $key => [$target, $kind, $index]) {
                    $accessories[$key] = [];
                    try {
                        $accessories[$key] = $kind === 'PVI'
                            ? $client->readInverterPhasePowers(...[...$endpoints[$target], $index])
                            : $client->readDetails(...[...$endpoints[$target], $kind, $index]);
                    } catch (RuntimeException $error) {
                        $this->SendDebug('RSCP Zubehör ' . $key, $error->getMessage(), 0);
                    }
                }
                $deviceDetails = [];
                foreach ($extended as $key => [$target, $group, $index]) {
                    try {
                        $deviceDetails[$key] = $client->readDetails(...[...$endpoints[$target], $group, $index]);
                    } catch (RuntimeException $error) {
                        $this->SendDebug('RSCP Gerätedetails ' . $key, $error->getMessage(), 0);
                    }
                }
                $this->SetBuffer('DeviceDetails', json_encode($deviceDetails, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                $this->SetBuffer('Details', json_encode($accessories, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
                $this->SetBuffer('LastDetailRead', (string) time());
                $this->SetBuffer('DetailRequestSignature', $signature);
            }
            $this->publish(['primary' => isset($endpoints['farm']) ? 'farm' : 'main',
                'samples' => $samples, 'accessories' => $accessories, 'deviceDetails' => $deviceDetails,
                'visualizationMeters' => $this->visualizationMeterKeys($this->inventory()),
                'status' => $samples === [] ? 'Keine RSCP-Livewerte empfangen.' : 'Live-Abfrage abgeschlossen.']);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Prefer the farm controller's meter for the farm balance. */
    private function visualizationMeterKeys(array $inventory): array
    {
        $keys = [];
        $farmMatches = 0;
        foreach ($inventory as $device => $entries) {
            $matches = array_values(array_filter($entries,
                static fn (array $entry): bool => ($entry[0] ?? '') === 'PM' && ($entry[2] ?? null) === 4));
            if ($device === 'farm') {
                $farmMatches = count($matches);
            }
            if (count($matches) === 1) {
                $keys[$device] = $device . ':PM:' . $matches[0][1];
            }
        }
        if ($farmMatches === 0 && isset($keys['main'])) {
            $keys['farm'] = $keys['main'];
        }
        return $keys;
    }

    private function accessoryRequests(array $endpoints): array
    {
        $requests = [];
        $inventory = $this->inventory();
        $meterKeys = $this->visualizationMeterKeys($inventory);
        foreach (IPS_GetInstanceListByModuleID('{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}') as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID) {
                continue;
            }
            $kind = IPS_GetProperty($id, 'Kind');
            $target = IPS_GetProperty($id, 'Target');
            $index = IPS_GetProperty($id, 'Index');
            if ($kind === 'overview' && !(int) IPS_GetProperty($id, 'VisualizationMeter')) {
                $lookup = $target === 'all' ? (isset($endpoints['farm']) ? 'farm' : 'main') : $target;
                $key = $meterKeys[$lookup] ?? null;
                if ($key !== null) {
                    [$device, $group, $meterIndex] = explode(':', $key);
                    if (isset($endpoints[$device])) {
                        $requests[$key] = [$device, $group, (int) $meterIndex];
                    }
                }
            }
            if ($target !== 'all') {
                if (isset($endpoints[$target]) && in_array($kind, ['PM', 'WB', 'PVI'], true)
                    && $index >= 0 && $index <= 254) {
                    $requests[$target . ':' . $kind . ':' . $index] = [$target, $kind, $index];
                }
                continue;
            }
            $detail = $kind === 'wallbox' ? 'WB' : $kind;
            foreach ($inventory as $device => $entries) {
                foreach ($entries as [$detected, $deviceIndex]) {
                    if ($detected === $detail && isset($endpoints[$device])) {
                        $requests[$device . ':' . $detail . ':' . $deviceIndex] = [$device, $detail, $deviceIndex];
                    }
                }
            }
        }
        ksort($requests);
        return $requests;
    }

    /** Query additional groups only while at least one connected device requests them. */
    private function extendedDetailRequests(array $endpoints): array
    {
        $requests = [];
        $primary = isset($endpoints['farm']) ? 'farm' : 'main';
        $inventory = $this->inventory();
        foreach (IPS_GetInstanceListByModuleID('{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}') as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID || !IPS_GetProperty($id, 'ExposeDeviceDetails')) {
                continue;
            }
            $kind = IPS_GetProperty($id, 'Kind');
            $target = IPS_GetProperty($id, 'Target');
            if ($kind === 'overview' || $kind === 'battery') {
                $device = $target === 'all' ? $primary : $target;
                $group = $kind === 'overview' ? 'EMS' : 'BAT';
                if (isset($endpoints[$device])) {
                    $requests[$device . ':' . $group . ':0'] = [$device, $group, 0];
                }
                continue;
            }
            if ($kind === 'PVI' && $target !== 'all' && isset($endpoints[$target])) {
                $index = IPS_GetProperty($id, 'Index');
                if ($index >= 0 && $index <= 254) {
                    $requests[$target . ':PVI:' . $index] = [$target, 'PVI', $index];
                }
                continue;
            }
            if (($kind !== 'PVI' || $target !== 'all') && ($kind !== 'wallbox' || $target === 'all')) {
                continue;
            }
            $group = $kind === 'wallbox' ? 'WB' : 'PVI';
            foreach ($inventory as $device => $entries) {
                if (!isset($endpoints[$device]) || ($target !== 'all' && $device !== $target)) {
                    continue;
                }
                foreach ($entries as [$detected, $index]) {
                    if ($detected === $group) {
                        $requests[$device . ':' . $group . ':' . $index] = [$device, $group, $index];
                    }
                }
            }
        }
        return $requests;
    }

    /** Execute a command only for an explicitly enabled battery instance on this splitter. */
    public function ApplyBatteryCommand(int $device, string $requestedTarget, string $command): string
    {
        if (!IPS_InstanceExists($device)) {
            throw new RuntimeException('Die Batterieinstanz ist nicht vorhanden.');
        }
        $instance = IPS_GetInstance($device);
        if ($instance['ConnectionID'] !== $this->InstanceID
            || $instance['ModuleInfo']['ModuleID'] !== '{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}'
            || IPS_GetProperty($device, 'Kind') !== 'battery' || !IPS_GetProperty($device, 'AllowBatteryWrites')) {
            throw new RuntimeException('Zuerst RSCP-Schreibbefehle in der Batterieinstanz freigeben.');
        }
        if (IPS_GetInstance($this->InstanceID)['InstanceStatus'] !== IS_ACTIVE) {
            throw new RuntimeException('Der RSCP-Splitter ist nicht aktiv.');
        }
        $data = json_decode($command, true, 512, JSON_THROW_ON_ERROR);
        $target = IPS_GetProperty($device, 'Target');
        $overview = in_array($target, ['all', 'farm'], true);
        $target = $overview ? $requestedTarget : $target;
        $endpoints = $this->endpoints();
        $farm = $overview && $target === 'farm';
        if ($farm && !isset($endpoints['farm'], $endpoints['main'], $endpoints['peer'])) {
            throw new RuntimeException('Für „Farm – alle Geräte“ müssen Hauptgerät und zweites Farmgerät als Einzelgeräte im Splitter eingerichtet sein.');
        }
        if (!$farm && (!in_array($target, ['main', 'peer'], true) || !isset($endpoints[$target]))) {
            throw new RuntimeException('Das gewählte Einzelgerät ist im Splitter nicht eingerichtet.');
        }
        $lock = 'E3DCS.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            throw new RuntimeException('Eine RSCP-Abfrage läuft bereits. Bitte erneut versuchen.');
        }
        try {
            $client = new \E3DCConnector\FarmRscp($this->ReadPropertyString('Key'));
            if (isset($data['deleteNamedPeriod'])) {
                if ($farm || !is_array($data['deleteNamedPeriod']) || $requestedTarget !== $target) {
                    throw new RuntimeException('Zum Löschen muss genau ein Eintrag mit Zielgerät gewählt sein.');
                }
                $client->deleteNamedIdlePeriod(...[...$endpoints[$target], $data['deleteNamedPeriod']]);
                return 'Sperrzeit gelöscht. Die verbleibende Liste wurde vom Gerät zurückgelesen.';
            }
            if (isset($data['namedPeriod'])) {
                $period = $data['namedPeriod'];
                if (!is_array($period) || !is_string($period['name'] ?? null)
                    || !is_int($period['type'] ?? null) || !is_int($period['days'] ?? null)
                    || !is_bool($period['active'] ?? null) || !is_string($period['start'] ?? null)
                    || !is_string($period['end'] ?? null)) {
                    throw new RuntimeException('Ungültige RSCP-V2-Sperrzeit.');
                }
                $members = $farm ? ['main', 'peer'] : [$target];
                foreach ($members as $member) {
                    $client->readNamedIdlePeriods(...$endpoints[$member]);
                }
                $results = [];
                foreach ($members as $member) {
                    try {
                        $client->writeNamedIdlePeriod(...[...$endpoints[$member], $period]);
                        $message = 'Sperrzeitenliste bestätigt und zurückgelesen.';
                    } catch (RuntimeException $error) {
                        $message = 'Nicht verifiziert. ' . $error->getMessage();
                    }
                    $results[] = ($member === 'main' ? 'Hauptgerät' : 'Zweites Farmgerät') . ' – ' . $message;
                }
                return implode("\n", $results);
            }
            $period = $data['period'] ?? null;
            if (is_array($period) && array_is_list($period) && count($period) === 5
                && is_int($period[0]) && is_int($period[1]) && is_bool($period[2])
                && is_string($period[3]) && is_string($period[4])) {
                // Retain the read-before-write requirement for script calls as well.
                foreach ($farm ? ['main', 'peer'] : [$target] as $member) {
                    $client->readIdlePeriods(...$endpoints[$member]);
                }
                if ($farm) {
                    $results = [];
                    foreach (['main' => 'Hauptgerät', 'peer' => 'Zweites Farmgerät'] as $member => $label) {
                        try {
                            $periods = $client->writeIdlePeriod(...[...$endpoints[$member], ...$period]);
                            $this->storeIdlePeriods($member, $endpoints[$member], $periods);
                            $result = 'bestätigt und zurückgelesen';
                        } catch (RuntimeException $error) {
                            $this->storeIdlePeriods($member, $endpoints[$member], null);
                            $result = 'nicht verifiziert – ' . $error->getMessage();
                        }
                        $results[] = $label . ': ' . $result;
                    }
                    return implode("\n", $results);
                }
                try {
                    $periods = $client->writeIdlePeriod(...[...$endpoints[$target], ...$period]);
                } catch (RuntimeException $error) {
                    $this->storeIdlePeriods($target, $endpoints[$target], null);
                    throw $error;
                }
                $this->storeIdlePeriods($target, $endpoints[$target], $periods);
                return 'Sperrzeit vom E3/DC-Gerät bestätigt und zurückgelesen.';
            }
            if (!$overview && is_string($data['setting'] ?? null) && is_int($data['value'] ?? null)) {
                $client->writeSetting(...[...$endpoints[$target], $data['setting'], $data['value']]);
                return 'RSCP-Befehl vom E3/DC-Gerät bestätigt.';
            }
            throw new RuntimeException('Ungültiger RSCP-Befehl für diese Batterieinstanz.');
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    public function GetNamedBatteryIdlePeriods(int $device, string $requestedTarget): string
    {
        if (!IPS_InstanceExists($device)) {
            throw new RuntimeException('Die Batterieinstanz ist nicht vorhanden.');
        }
        $instance = IPS_GetInstance($device);
        if ($instance['ConnectionID'] !== $this->InstanceID
            || $instance['ModuleInfo']['ModuleID'] !== '{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}'
            || IPS_GetProperty($device, 'Kind') !== 'battery') {
            throw new RuntimeException('Ungültige Batterieinstanz.');
        }
        $target = IPS_GetProperty($device, 'Target');
        $target = in_array($target, ['all', 'farm'], true) ? $requestedTarget : $target;
        $members = match ($target) {
            'farm' => ['main', 'peer'],
            'main', 'peer' => [$target],
            default => throw new RuntimeException('Bitte ein Zielgerät wählen.')
        };
        if (IPS_GetInstance($this->InstanceID)['InstanceStatus'] !== IS_ACTIVE) {
            throw new RuntimeException('Der RSCP-Splitter ist nicht aktiv.');
        }
        $endpoints = $this->endpoints();
        $lock = 'E3DCS.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            throw new RuntimeException('Eine RSCP-Abfrage läuft bereits. Bitte erneut versuchen.');
        }
        try {
            $client = new \E3DCConnector\FarmRscp($this->ReadPropertyString('Key'));
            $result = ['periods' => [], 'errors' => []];
            foreach ($members as $member) {
                try {
                    if (!isset($endpoints[$member])) {
                        throw new RuntimeException('Das gewählte Einzelgerät ist im Splitter nicht eingerichtet.');
                    }
                    $result['periods'][$member] = $client->readNamedIdlePeriods(...$endpoints[$member]);
                } catch (RuntimeException $error) {
                    $result['errors'][$member] = $error->getMessage();
                }
            }
            return json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    /** Read schedules or return the most recent verified values for the same endpoints. */
    public function GetBatteryIdlePeriods(int $device, string $requestedTarget, bool $refresh): string
    {
        if (!IPS_InstanceExists($device)) {
            return '{}';
        }
        $instance = IPS_GetInstance($device);
        if ($instance['ConnectionID'] !== $this->InstanceID
            || $instance['ModuleInfo']['ModuleID'] !== '{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}'
            || IPS_GetProperty($device, 'Kind') !== 'battery') {
            return '{}';
        }
        $target = IPS_GetProperty($device, 'Target');
        if (in_array($target, ['all', 'farm'], true)) {
            $target = $requestedTarget;
        }
        $targets = match ($target) {
            'farm' => ['main', 'peer'],
            'main', 'peer' => [$target],
            default => []
        };
        $endpoints = $this->endpoints();
        $result = [];
        if ($refresh) {
            if (IPS_GetInstance($this->InstanceID)['InstanceStatus'] !== IS_ACTIVE) {
                throw new RuntimeException('Der RSCP-Splitter ist nicht aktiv.');
            }
            $lock = 'E3DCS.' . $this->InstanceID;
            if (!IPS_SemaphoreEnter($lock, 1000)) {
                throw new RuntimeException('Eine RSCP-Abfrage läuft bereits. Bitte erneut versuchen.');
            }
            try {
                $client = new \E3DCConnector\FarmRscp($this->ReadPropertyString('Key'));
                foreach ($targets as $member) {
                    if (!isset($endpoints[$member])) {
                        continue;
                    }
                    try {
                        $periods = $client->readIdlePeriods(...$endpoints[$member]);
                        $this->storeIdlePeriods($member, $endpoints[$member], $periods);
                    } catch (RuntimeException $error) {
                        $this->storeIdlePeriods($member, $endpoints[$member], null);
                        $this->SendDebug('RSCP Sperrzeiten ' . $member, $error->getMessage(), 0);
                    }
                }
            } finally {
                IPS_SemaphoreLeave($lock);
            }
        }
        $saved = json_decode($this->ReadAttributeString('BatteryIdlePeriods'), true) ?? [];
        foreach ($targets as $member) {
            if (isset($endpoints[$member]) && ($saved[$member]['endpoint'] ?? null) === array_slice($endpoints[$member], 0, 2)
                && is_array($saved[$member]['periods'] ?? null)) {
                $result[$member] = $saved[$member]['periods'];
            }
        }
        return json_encode($result, JSON_THROW_ON_ERROR);
    }

    private function storeIdlePeriods(string $target, array $endpoint, ?array $periods): void
    {
        $saved = json_decode($this->ReadAttributeString('BatteryIdlePeriods'), true) ?? [];
        $saved[$target] = ['endpoint' => array_slice($endpoint, 0, 2), 'periods' => $periods];
        $this->WriteAttributeString('BatteryIdlePeriods', json_encode($saved, JSON_THROW_ON_ERROR));
    }

    private function inventoryTopology(): array
    {
        return array_map(static fn (array $endpoint): array => array_slice($endpoint, 0, 2), $this->endpoints());
    }

    private function inventory(): array
    {
        $stored = json_decode($this->ReadAttributeString('Inventory'), true) ?? [];
        return ($stored['topology'] ?? null) === $this->inventoryTopology() ? ($stored['devices'] ?? []) : [];
    }

    private function ensureAccessoryInventory(\E3DCConnector\FarmRscp $client, array $endpoints): void
    {
        $stored = json_decode($this->ReadAttributeString('Inventory'), true) ?? [];
        $sameTopology = ($stored['topology'] ?? null) === $this->inventoryTopology();
        if ($sameTopology && time() - ($stored['scannedAt'] ?? 0) < 300) {
            return;
        }
        $inventory = $sameTopology ? ($stored['devices'] ?? []) : [];
        $detected = [];
        foreach ($inventory as $entries) {
            foreach ($entries as [$group]) {
                $detected[$group] = true;
            }
        }
        foreach (IPS_GetInstanceListByModuleID('{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}') as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID) {
                continue;
            }
            $kind = IPS_GetProperty($id, 'Kind');
            $group = $kind === 'wallbox' ? 'WB' : $kind;
            if ((IPS_GetProperty($id, 'Target') === 'all' && in_array($group, ['PM', 'PVI', 'WB'], true)
                    && !isset($detected[$group]))
                || ($inventory === [] && $kind === 'overview' && !(int) IPS_GetProperty($id, 'VisualizationMeter'))) {
                $this->scanAccessoryInventory($client, $endpoints);
                return;
            }
        }
    }

    private function scanAccessoryInventory(\E3DCConnector\FarmRscp $client, array $endpoints): array
    {
        $topology = array_map(static fn (array $endpoint): array => array_slice($endpoint, 0, 2), $endpoints);
        $stored = json_decode($this->ReadAttributeString('Inventory'), true) ?? [];
        $inventory = [];
        $warnings = [];
        foreach ($endpoints as $target => $endpoint) {
            $result = $client->readAccessoryInventory(...$endpoint);
            $previous = ($stored['topology'][$target] ?? null) === $topology[$target]
                ? ($stored['devices'][$target] ?? []) : [];
            // Replace successful groups, including valid empty responses. Keep failed groups for this endpoint only.
            $known = [];
            foreach ($previous as $row) {
                if (!in_array($row[0], $result['completedGroups'], true)) {
                    $known[$row[0] . ':' . $row[1]] = $row;
                }
            }
            foreach ($result['entries'] as $row) {
                $known[$row[0] . ':' . $row[1]] = $row;
            }
            $inventory[$target] = array_values($known);
            if ($result['warning'] !== '') {
                $warnings[] = $target . ' – ' . $result['warning'];
                $this->SendDebug('Zubehörsuche ' . $target, $result['warning'], 0);
            }
        }
        $this->WriteAttributeString('Inventory', json_encode([
            'topology' => $topology, 'devices' => $inventory, 'scannedAt' => time()
        ], JSON_THROW_ON_ERROR));
        return $warnings;
    }

    /** Refresh the inventory on explicit request from the configurator. */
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
            $warnings = $this->scanAccessoryInventory($client, $this->endpoints());
            $this->SetBuffer('LastDetailRead', '0');
            return $warnings === [] ? 'Gerätesuche abgeschlossen.'
                : "Gerätesuche teilweise fehlgeschlagen. Letzte bekannte Einträge bleiben sichtbar.\n" . implode("\n", $warnings);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }


    private function rscpCredentials(): ?array
    {
        $user = $this->ReadPropertyString('User');
        $password = $this->ReadPropertyString('Password');
        $key = $this->ReadPropertyString('Key');
        return $this->ReadPropertyBoolean('UseRscp') && $user !== '' && $password !== '' && $key !== ''
            ? [$user, $password, $key] : null;
    }

    private function hasFarmPeer(): bool
    {
        $peer = trim($this->ReadPropertyString('Peer'));
        return $peer !== trim($this->ReadPropertyString('Host')) && filter_var($peer, FILTER_VALIDATE_IP) !== false;
    }

    /** Fill in confirmed results in the open form. Symcon saves them on Apply. */
    public function DiscoverLAN(string $network, string $host, string $mode): string
    {
        if (!$this->ReadPropertyBoolean('Active') || $this->rscpCredentials() === null) {
            return 'Zuerst den Splitter aktivieren und die RSCP-Zugangsdaten speichern.';
        }
        $lock = 'E3DCS.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return 'Eine RSCP-Abfrage läuft bereits. Bitte erneut versuchen.';
        }
        try {
            $result = $this->findDevices($network, $host, $this->ReadPropertyInteger('DevicePort'), $mode);
            if (!isset($result['master'])) {
                return $result['message'];
            }
            $this->UpdateFormField('Mode', 'value', $result['mode']);
            $this->UpdateFormField('Host', 'value', $result['master']);
            if ($result['second'] !== '') {
                $this->UpdateFormField('Peer', 'value', $result['second']);
            }
            return $result['message'] . "\n\nDie gefundenen Adressen stehen im Formular. Zum Speichern Änderungen übernehmen.";
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    public function TestConnections(): string
    {
        $credentials = $this->rscpCredentials();
        $endpoints = $this->endpoints();
        if ($credentials === null || $endpoints === []) {
            return 'Zuerst IP-Adresse und RSCP-Zugangsdaten speichern.';
        }
        $lock = 'E3DCS.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1000)) {
            return 'Eine RSCP-Abfrage läuft bereits. Bitte erneut versuchen.';
        }
        try {
            $labels = ['farm' => 'Farmcontroller', 'main' => 'Hauptgerät', 'peer' => 'Zweites Farmgerät'];
            $lines = [];
            foreach ($endpoints as $target => $endpoint) {
                try {
                    (new \E3DCConnector\FarmRscp($credentials[2]))->testAuthentication(...$endpoint);
                    $result = 'Anmeldung erfolgreich.';
                } catch (RuntimeException $error) {
                    $result = $error->getMessage();
                }
                $lines[] = $labels[$target] . ' – ' . $result;
            }
            return implode("\n", $lines);
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function findDevices(string $network, string $master, int $port, string $mode): array
    {
        $savedMaster = trim($this->ReadPropertyString('Host'));
        $network = trim($network);
        if ($network === '') {
            $network = trim($master);
        }
        if ($network === '') {
            $network = $savedMaster;
        }
        $localPrefixes = $this->localIPv4Prefixes();
        $prefixes = $localPrefixes;
        if ($network !== '') {
            $address = preg_replace('~\s*/\s*24$~', '', $network);
            if (preg_match('/^([0-9]{1,3}\.){2}[0-9]{1,3}\.?$/', $address)) {
                $address = rtrim($address, '.') . '.0';
            }
            if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return ['message' => 'Das LAN-Suchnetz muss eine IPv4-Adresse oder ein IPv4-/24-Netz sein. Eingegeben: ' . $network];
            }
            $prefixes = [substr($address, 0, strrpos($address, '.') + 1)];
        }
        if ($prefixes === []) {
            return ['message' => 'Symcon hat keine nutzbare lokale IPv4-Adresse gefunden. Bei Docker oder VLAN das LAN-Suchnetz angeben.'];
        }
        if ($port === 0) {
            $port = $this->ReadPropertyInteger('DevicePort');
        }
        if ($port < 1 || $port > 65535) {
            return ['message' => 'RSCP-Port zwischen 1 und 65535 eingeben.'];
        }
        $masterIp = $savedMaster !== '' ? $savedMaster : trim($master);
        $farmPort = $this->ReadPropertyInteger('FarmPort');
        $searchFarm = $mode !== 'single' && $farmPort > 0 && $farmPort <= 65535 && $farmPort !== $port;
        $matches = [];
        $searched = [];
        foreach ($prefixes as $prefix) {
            if (!in_array($prefix, $localPrefixes, true)
                && !preg_match('/^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)/', $prefix)
                && (!filter_var($savedMaster, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                    || !str_starts_with($savedMaster, $prefix)
                    || ($this->discoverIdentity($savedMaster, $port) === null
                        && (!$searchFarm || !$this->discoverFarmController($savedMaster, $farmPort))))) {
                return ['message' => 'Dieses Suchnetz muss am Symcon-Server anliegen oder ein gespeichertes, erreichbares E3/DC-Gerät enthalten.'];
            }
            $searched[] = $prefix . '0/24';
            $devices = $this->scanDeviceSubnet($prefix, $port, false);
            if ($searchFarm) {
                foreach ($this->scanDeviceSubnet($prefix, $farmPort, true) as $address => $controller) {
                    $devices[$address] = array_replace($controller, $devices[$address] ?? [], ['farmMeter' => true]);
                }
            }
            $matches += $devices;
        }
        if ($matches === []) {
            $ports = $searchFarm ? $port . ' und ' . $farmPort : (string) $port;
            return ['message' => 'Kein E3/DC-Gerät mit erfolgreicher RSCP-Abfrage gefunden. Suchnetze: '
                . implode(', ', $searched) . '. RSCP-Ports: ' . $ports . '.'];
        }

        $lines = [];
        foreach ($matches as $host => $device) {
            $lines[] = $host . ($device['farmMeter'] ? ' – E3/DC Farmcontroller' : ' – E3/DC Gerät')
                . ($device['serial'] !== '' ? ' – ' . $device['serial'] : '');
        }
        $summary = implode("\n", $lines);
        return $this->classifyDiscoveredDevices($matches, $masterIp, $mode, $port, $summary);
    }

    // Two responding RSCP devices are not sufficient to infer a farm: prefer
    // the identified controller, or an assignment that the operator already saved.
    private function classifyDiscoveredDevices(array $matches, string $masterIp, string $mode, int $port, string $summary): array
    {
        $farmMasters = array_keys(array_filter($matches, static fn (array $device): bool => $device['farmMeter']));
        if ($mode === 'farm' && count($matches) === 1) {
            return ['message' => $summary . "\n\nNur ein RSCP-Endpunkt bestätigt. Beide Farmgeräte müssen erreichbar sein, bevor die Zuordnung gespeichert wird."];
        }
        if ($mode === 'single' || count($matches) === 1) {
            $host = $masterIp !== '' ? $masterIp : array_key_first($matches);
            if (!isset($matches[$host]) || (count($matches) > 1 && $masterIp === '')) {
                return ['message' => $summary . "\n\nFür ein Einzelgerät bitte die gewünschte IP-Adresse wählen."];
            }
            if ($mode !== 'single' && $this->hasFarmPeer()) {
                return ['message' => $summary . "\n\nDie vorhandene Farmkonfiguration bleibt erhalten."];
            }
            $detectedMode = $mode !== 'single' && ($farmMasters !== [] || $mode === 'farm') ? 'farm' : 'single';
            $caption = $detectedMode === 'farm' ? 'Farmmaster erkannt. Weiteres Farmgerät fehlt.' : 'Einzelgerät erkannt.';
            return ['message' => $summary . "\n" . $caption, 'master' => $host, 'second' => '',
                'mode' => $detectedMode, 'port' => $port];
        }
        if (count($matches) !== 2) {
            return ['message' => $summary . "\n\nBitte Hauptgerät und gegebenenfalls das zweite Farmgerät anhand der Treffer eintragen."];
        }
        $serials = array_column($matches, 'serial');
        if ($serials[0] !== '' && $serials[0] === $serials[1]) {
            return ['message' => $summary . "\n\nBeide Adressen melden dieselbe Seriennummer."];
        }
        if (count($farmMasters) === 1) {
            $masterIp = $farmMasters[0];
        } elseif (!$this->hasFarmPeer() || !isset($matches[trim($this->ReadPropertyString('Peer'))])
            || $masterIp === trim($this->ReadPropertyString('Peer'))) {
            return ['message' => $summary . "\n\nZwei Geräte gefunden, aber kein eindeutiger Farmmaster. Bitte die Betriebsart manuell wählen."];
        }
        if (!isset($matches[$masterIp])) {
            return ['message' => $summary . "\n\nDer Farmmaster konnte nicht eindeutig zugeordnet werden. Bitte die Farmmaster-IP hinterlegen."];
        }

        $secondIp = array_key_first(array_diff_key($matches, [$masterIp => true]));
        if (substr($masterIp, 0, strrpos($masterIp, '.')) !== substr($secondIp, 0, strrpos($secondIp, '.'))) {
            return ['message' => $summary . "\n\nDie Geräte liegen in unterschiedlichen Suchnetzen. Bitte das Farmnetz angeben."];
        }
        return [
            'message' => "Farmmaster: $masterIp – " . $matches[$masterIp]['serial']
                . "\nZweites Farmgerät: $secondIp – " . $matches[$secondIp]['serial'],
            'master' => $masterIp,
            'second' => $secondIp,
            'mode' => 'farm',
            'port' => $port
        ];
    }

    private function localIPv4Prefixes(): array
    {
        $prefixes = [];
        foreach (Sys_GetNetworkInfo() as $adapter) {
            $address = $adapter['IP'] ?? '';
            if (!is_string($address) || !filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || preg_match('/^(0|127|169\.254)\./', $address)
                || (int) explode('.', $address, 2)[0] >= 224) {
                continue;
            }
            $prefixes[substr($address, 0, strrpos($address, '.') + 1)] = true;
        }
        return array_keys($prefixes);
    }

    private function scanDeviceSubnet(string $prefix, int $port, bool $farmController): array
    {
        $matches = [];
        foreach (array_chunk(range(1, 254), 24) as $batch) {
            $pending = [];
            foreach ($batch as $lastOctet) {
                $host = $prefix . $lastOctet;
                $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errorCode, $errorText, 0.25,
                    STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
                if ($socket !== false) {
                    $pending[$host] = $socket;
                }
            }
            try {
                $deadline = microtime(true) + 0.3;
                while ($pending !== [] && microtime(true) < $deadline) {
                    $writable = $pending;
                    $readable = null;
                    $exceptions = null;
                    $remaining = max(0, (int) (($deadline - microtime(true)) * 1000000));
                    if (@stream_select($readable, $writable, $exceptions, 0, $remaining) < 1) {
                        break;
                    }
                    foreach ($writable as $host => $socket) {
                        unset($pending[$host]);
                        try {
                            if (@stream_socket_get_name($socket, true) === false) {
                                continue;
                            }
                            if ($farmController) {
                                if ($this->discoverFarmController($host, $port)) {
                                    $matches[$host] = ['serial' => '', 'farmMeter' => true];
                                }
                            } else {
                                $identity = $this->discoverIdentity($host, $port);
                                if ($identity !== null) {
                                    $matches[$host] = $identity + ['farmMeter' => false];
                                }
                            }
                        } catch (RuntimeException $error) {
                            // The port can be open on devices that do not answer as an E3/DC RSCP endpoint.
                        } finally {
                            fclose($socket);
                        }
                    }
                }
            } finally {
                foreach ($pending as $socket) {
                    fclose($socket);
                }
            }
        }

        return $matches;
    }

    private function discoverFarmController(string $host, int $port): bool
    {
        $credentials = $this->rscpCredentials();
        if ($credentials === null) {
            return false;
        }
        [$user, $password, $key] = $credentials;
        try {
            $day = (new DateTimeImmutable(date('Y-m-d'), new DateTimeZone('UTC')))->getTimestamp();
            $energy = (new \E3DCConnector\FarmRscp($key))->readDayEnergyWh($host, $port, $user, $password, $day);
            return isset($energy['DB_DC_POWER']);
        } catch (RuntimeException) {
            return false;
        }
    }

    private function discoverIdentity(string $host, int $port): ?array
    {
        $credentials = $this->rscpCredentials();
        if ($credentials === null) {
            return null;
        }
        [$user, $password, $key] = $credentials;
        try {
            return (new \E3DCConnector\FarmRscp($key))->readIdentity($host, $port, $user, $password);
        } catch (RuntimeException) {
            return null;
        }
    }

    /** Read capacity settings once per snapshot from battery instances on this splitter. */
    private function withBatteryCapacities(array $snapshot): array
    {
        $endpoints = $this->endpoints();
        $values = [];
        foreach (IPS_GetInstanceListByModuleID('{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}') as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] !== $this->InstanceID || IPS_GetProperty($id, 'Kind') !== 'battery') {
                continue;
            }
            $target = IPS_GetProperty($id, 'Target');
            if ($target === 'main' || ($target === 'peer' && isset($endpoints['peer']))) {
                $capacity = (float) IPS_GetProperty($id, 'BatteryCapacityKWh');
                if (is_finite($capacity) && $capacity > 0) {
                    $values[$target][(string) $capacity] = $capacity;
                }
            }
        }
        $snapshot['primary'] = isset($endpoints['farm']) ? 'farm' : 'main';
        $snapshot['batteryCapacities'] = [];
        foreach ($values as $target => $configured) {
            if (count($configured) === 1) {
                $snapshot['batteryCapacities'][$target] = reset($configured);
            }
        }
        return $snapshot;
    }

    private function publish(array $snapshot): void
    {
        $snapshot = $this->withBatteryCapacities($snapshot);
        $this->SetBuffer('Snapshot', json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        $this->SendDataToChildren(json_encode(['DataID' => '{1FE755F3-0303-4986-A350-855E2C2B7712}', 'Snapshot' => $snapshot],
            JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
