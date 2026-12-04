<?php

declare(strict_types=1);

class E3DCSetup extends IPSModule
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

    public function GetConfigurationForm(): string
    {
        $rows = [];
        if ($this->HasActiveParent()) {
            $reply = $this->SendDataToParent(json_encode(['DataID' => '{52F4A911-7B99-46ED-B7EF-24E203F91619}']));
            $data = is_string($reply) ? (json_decode($reply, true) ?? []) : [];
            $parent = IPS_GetInstance($this->InstanceID)['ConnectionID'];
            $existing = [];
            foreach (IPS_GetInstanceListByModuleID('{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}') as $id) {
                if (IPS_GetInstance($id)['ConnectionID'] === $parent) {
                    $key = implode(':', [IPS_GetProperty($id, 'Target'), IPS_GetProperty($id, 'Kind'), IPS_GetProperty($id, 'Index')]);
                    $existing[$key] = $id;
                }
            }
            $labels = ['farm' => 'Farmcontroller', 'main' => 'Hauptgerät', 'peer' => 'Zweites Farmgerät'];
            foreach ($data['targets'] ?? [] as $target) {
                if (!isset($labels[$target])) {
                    continue;
                }
                $label = $labels[$target];
                foreach (['overview' => 'Energieübersicht', 'battery' => 'Batterie', 'wallbox' => 'Wallbox-Übersicht'] as $kind => $name) {
                    $rows[] = $this->row($target, $kind, 0, $name . ' – ' . $label, $existing);
                }
                foreach ($data['inventory'][$target] ?? [] as [$kind, $index]) {
                    $name = match ($kind) {
                        'WB' => 'Wallbox',
                        'PVI' => 'Wechselrichter',
                        default => 'Leistungsmesser'
                    };
                    $rows[] = $this->row($target, $kind, $index, $name . ' ' . $index . ' – ' . $label, $existing);
                }
            }
        }
        return json_encode(['actions' => [
            ['type' => 'Label', 'caption' => 'RSCP-Splitter einrichten. Danach die gewünschten Messinstanzen in dieser Liste anlegen.'],
            ['type' => 'Configurator', 'name' => 'Devices', 'caption' => 'Messinstanzen', 'rowCount' => 12,
                'columns' => [['label' => 'Messinstanz', 'name' => 'name', 'width' => 'auto']], 'values' => $rows]
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    private function row(string $target, string $kind, int $index, string $name, array $existing): array
    {
        return ['name' => $name, 'instanceID' => $existing[$target . ':' . $kind . ':' . $index] ?? 0,
            'create' => ['moduleID' => '{AE0FEFD9-A828-4D86-AB88-A87A28AA6CAE}', 'name' => 'E3/DC Connector - Geräte - ' . $name,
                'configuration' => ['Target' => $target, 'Kind' => $kind, 'Index' => $index], 'location' => []]];
    }
}
