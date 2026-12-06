<?php

declare(strict_types=1);

class E3DCKonfigurator extends IPSModule
{
    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->ConnectParent('{FBE39AE9-665A-4C72-9735-0182FB22AD34}');
    }

    public function ReceiveData($JSONString)
    {
        // The configuration form requests current metadata from its own splitter.
    }

    public function SearchDevices(): string
    {
        if (!$this->HasActiveParent()) {
            return 'Zuerst den RSCP-Splitter einrichten und aktivieren.';
        }
        $splitter = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $message = E3DCS_ScanAccessories($splitter);
        $this->UpdateFormField('Devices', 'values', json_encode($this->deviceRows(), JSON_THROW_ON_ERROR));
        return $message;
    }

    public function GetConfigurationForm(): string
    {
        return json_encode(['actions' => [
            ['type' => 'Button', 'caption' => 'Nach Geräten suchen', 'onClick' => 'echo E3DCC_SearchDevices($id);'],
            ['type' => 'Configurator', 'name' => 'Devices', 'caption' => 'Übersichten und Einzelgeräte', 'rowCount' => 28,
                'columns' => [['caption' => 'Gerät', 'name' => 'name', 'width' => 'auto']], 'values' => $this->deviceRows()],
            ['type' => 'RowLayout', 'items' => [
                ['type' => 'Label', 'caption' => 'Autor des Moduls – Matthias Vogel', 'bold' => true],
                ['type' => 'Button', 'caption' => '📘 Dokumentation auf GitHub', 'link' => true,
                    'onClick' => "echo 'https://github.com/MCVnet/SYMCON_E3DC-Connector#readme';"]
            ]]
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    // The tree is only a selection in the form. Symcon creates devices side by side.
    private function deviceRows(): array
    {
        if (!$this->HasActiveParent()) {
            return [];
        }
        $reply = $this->SendDataToParent(json_encode(['DataID' => '{52F4A911-7B99-46ED-B7EF-24E203F91619}']));
        $data = is_string($reply) ? (json_decode($reply, true) ?? []) : [];
        $splitter = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        $existing = [];
        foreach (IPS_GetInstanceListByModuleID('{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}') as $id) {
            if (IPS_GetInstance($id)['ConnectionID'] === $splitter) {
                $key = implode(':', [IPS_GetProperty($id, 'Target'), IPS_GetProperty($id, 'Kind'), IPS_GetProperty($id, 'Index')]);
                $existing[$key] = $id;
            }
        }
        $labels = ['farm' => 'Farmcontroller', 'main' => 'Hauptgerät', 'peer' => 'Zweites Farmgerät'];
        $groups = [
            'overview' => ['Energieübersicht und Visualisierung', 'Energieübersicht und Visualisierung', 'overview', 10],
            'battery' => ['Batterien', 'Batterie', 'battery', 20],
            'PVI' => ['Wechselrichter', 'Wechselrichter', 'PVI', 30],
            'wallbox' => ['Wallboxen', 'Wallbox', 'WB', 40],
            'PM' => ['Leistungsmesser', 'Leistungsmesser', 'PM', 50]
        ];
        $rows = [];
        $targets = $data['targets'] ?? [];
        foreach ($groups as $kind => [$name, $singular, $detail, $position]) {
            $groupID = count($rows) + 1;
            $farmBattery = $kind === 'battery' && in_array('farm', $targets, true);
            $overviewTarget = $farmBattery && !isset($existing['all:battery:0']) ? 'farm' : 'all';
            $rows[] = $this->row($overviewTarget, $kind, 0, $name . ' - Übersicht', $existing, $position)
                + ['id' => $groupID, 'expanded' => true];
            $groupTargets = $farmBattery ? array_unique(array_merge(['main'], $targets)) : $targets;
            foreach ($groupTargets as $target) {
                if (!isset($labels[$target]) || ($farmBattery && $target === 'farm')) {
                    continue;
                }
                $label = $labels[$target];
                if (in_array($kind, ['overview', 'battery'], true)) {
                    $rows[] = $this->row($target, $kind, 0, $singular . ' – ' . $label, $existing, ++$position) + ['parent' => $groupID];
                    continue;
                }
                $indices = [];
                foreach ($data['inventory'][$target] ?? [] as [$detected, $index]) {
                    if ($detected === $detail) {
                        $indices[$index] = true;
                    }
                }
                foreach (array_keys($existing) as $key) {
                    [$configuredTarget, $configuredKind, $index] = explode(':', $key);
                    if ($configuredTarget === $target && $configuredKind === $detail) {
                        $indices[(int) $index] = true;
                    }
                }
                ksort($indices);
                foreach (array_keys($indices) as $index) {
                    $rows[] = $this->row($target, $detail, $index, $singular . ' ' . $index . ' – ' . $label, $existing, ++$position)
                        + ['parent' => $groupID];
                }
                if ($kind === 'wallbox' && isset($existing[$target . ':wallbox:0'])) {
                    $rows[] = $this->row($target, 'wallbox', 0, 'Wallbox-Übersicht – ' . $label, $existing, ++$position)
                        + ['parent' => $groupID];
                }
            }
        }
        return $rows;
    }

    private function row(string $target, string $kind, int $index, string $name, array $existing, int $position): array
    {
        return ['name' => $name, 'instanceID' => $existing[$target . ':' . $kind . ':' . $index] ?? 0,
            'create' => ['moduleID' => '{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}', 'name' => 'E3/DC Connector - Geräte - ' . $name,
                'configuration' => ['Target' => $target, 'Kind' => $kind, 'Index' => $index], 'location' => [], 'position' => $position]];
    }
}
