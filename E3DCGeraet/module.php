<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/EnergyFlowTile.php';

class E3DCGeraet extends IPSModule
{
    private const FIELDS = [
        'overview' => ['PV' => 'PV-Leistung (W)', 'House' => 'Verbrauch (W)', 'Grid' => 'Netzleistung (W)',
            'Battery' => 'Batterieleistung (W)', 'SOC' => 'Ladezustand (%)', 'WallboxPower' => 'Wallbox-Leistung (W)',
            'Autarky' => 'Momentanautarkie (%)'],
        'battery' => ['Battery' => 'Batterieleistung (W)', 'SOC' => 'Ladezustand (%)'],
        'wallbox' => ['WallboxPower' => 'Wallbox-Leistung (W)', 'WallboxSolar' => 'Wallbox-Solarleistung (W)'],
        'PM' => ['PowerTotal' => 'Leistung gesamt (W)', 'PowerL1' => 'Leistung L1 (W)',
            'PowerL2' => 'Leistung L2 (W)', 'PowerL3' => 'Leistung L3 (W)'],
        'PVI' => ['PowerTotal' => 'AC-Leistung gesamt (W)', 'PowerL1' => 'AC-Leistung L1 (W)',
            'PowerL2' => 'AC-Leistung L2 (W)', 'PowerL3' => 'AC-Leistung L3 (W)'],
        'WB' => ['PowerTotal' => 'Ladeleistung (W)', 'PowerL1' => 'Leistung L1 (W)',
            'PowerL2' => 'Leistung L2 (W)', 'PowerL3' => 'Leistung L3 (W)']
    ];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyString('Kind', 'overview');
        $this->RegisterPropertyString('Target', 'main');
        $this->RegisterPropertyInteger('Index', 0);
        $this->RegisterPropertyString('Theme', 'light');
        $this->RegisterPropertyFloat('BatteryCapacityKWh', 0.0);
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->ConnectParent('{FBE39AE9-665A-4C72-9735-0182FB22AD34}');
        $this->RegisterVariableBoolean('Current', 'Messwerte aktuell', '', 0);
        $this->RegisterVariableString('Status', 'Datenstatus', '', 1);
        // Preserve previously archived values when the selected measurement set changes.
        $kind = $this->ReadPropertyString('Kind');
        $selected = self::FIELDS[$kind] ?? [];
        foreach (array_keys(array_merge(['EnergyFlow' => ''], ...array_values(self::FIELDS))) as $ident) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id !== false && IPS_VariableExists($id)) {
                IPS_SetHidden($id, !isset($selected[$ident]) && !($kind === 'overview' && $ident === 'EnergyFlow'));
            }
        }
        // Keep archived variables when changing view, but hide unrelated accessory readings.
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $id) {
            if (IPS_VariableExists($id) && str_starts_with(IPS_GetObject($id)['ObjectIdent'], 'AccessoryOverview_')) {
                IPS_SetHidden($id, true);
            }
        }
        $this->applyBatteryCapacity();
        $this->updateMeasurements([]);
        if ($this->HasActiveParent()) {
            $reply = $this->SendDataToParent(json_encode(['DataID' => '{52F4A911-7B99-46ED-B7EF-24E203F91619}']));
            $snapshot = is_string($reply) ? (json_decode($reply, true)['snapshot'] ?? []) : [];
            if (is_array($snapshot)) {
                $this->applyBatteryCapacity($snapshot);
                $this->updateMeasurements($snapshot);
            }
        }
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($form['elements'] as &$field) {
            if (($field['name'] ?? '') === 'BatteryCapacityKWh') {
                $field['visible'] = $this->hasManualBatteryCapacity(
                    $this->ReadPropertyString('Kind'), $this->ReadPropertyString('Target'));
            }
        }
        unset($field);
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function UpdateBatteryCapacityField(string $kind, string $target): void
    {
        $this->UpdateFormField('BatteryCapacityKWh', 'visible', $this->hasManualBatteryCapacity($kind, $target));
    }

    private function hasManualBatteryCapacity(string $kind, string $target): bool
    {
        return $kind === 'battery' && in_array($target, ['main', 'peer'], true);
    }

    private function applyBatteryCapacity(array $snapshot = []): void
    {
        $ident = 'BatteryCapacityKWh';
        $kind = $this->ReadPropertyString('Kind');
        $target = $this->ReadPropertyString('Target');
        $capacity = 0.0;
        if ($this->hasManualBatteryCapacity($kind, $target)) {
            $capacity = $this->ReadPropertyFloat($ident);
        } elseif ($kind === 'battery' && isset($snapshot['batteryCapacities'])) {
            $values = $snapshot['batteryCapacities'];
            if ($target === 'farm' || ($target === 'all' && ($snapshot['primary'] ?? '') === 'farm')) {
                if (isset($values['main'], $values['peer'])) {
                    $capacity = round($values['main'] + $values['peer'], 2);
                }
            } elseif ($target === 'all') {
                $capacity = $values['main'] ?? $this->ReadPropertyFloat($ident);
            }
        }
        $configured = is_finite($capacity) && $capacity > 0;
        if ($configured) {
            $this->RegisterVariableFloat($ident, 'Installierte Batteriekapazität (kWh)', '', 40);
            $this->SetValue($ident, $capacity);
        }
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id !== false && IPS_VariableExists($id)) {
            IPS_SetHidden($id, !$configured);
            if (!$configured) {
                $this->SetValue($ident, 0.0);
            }
        }
    }

    public function ReceiveData($JSONString)
    {
        $message = json_decode($JSONString, true);
        if (($message['DataID'] ?? '') === '{1FE755F3-0303-4986-A350-855E2C2B7712}' && is_array($message['Snapshot'] ?? null)) {
            if ($this->ReadPropertyString('Kind') === 'battery'
                && in_array($this->ReadPropertyString('Target'), ['all', 'farm'], true)) {
                $this->applyBatteryCapacity($message['Snapshot']);
            }
            $this->updateMeasurements($message['Snapshot']);
        }
    }

    private function updateMeasurements(array $snapshot): void
    {
        $kind = $this->ReadPropertyString('Kind');
        $target = $this->ReadPropertyString('Target');
        $samples = $snapshot['samples'] ?? [];
        $primary = $snapshot['primary'] ?? 'main';
        $power = $samples[$target === 'all' ? $primary : $target] ?? [];
        $fields = self::FIELDS[$kind] ?? [];
        if ($target === 'all' && in_array($kind, ['PM', 'PVI', 'wallbox'], true)) {
            [$extraValues, $extraFields] = $this->accessoryOverview($kind, $snapshot['accessories'] ?? []);
            $power = ($kind === 'wallbox' ? $power : []) + $extraValues;
            $fields = ($kind === 'wallbox' ? $fields : []) + $extraFields;
        } elseif (in_array($kind, ['PM', 'WB', 'PVI'], true)) {
            $key = $target . ':' . $kind . ':' . $this->ReadPropertyInteger('Index');
            $response = $snapshot['accessories'][$key] ?? [];
            $power = $kind === 'PVI' ? $response : $this->collectPhases($response);
            if ($power !== []) {
                $power['PowerTotal'] = array_sum($power);
            }
        }
        if (isset($power['House'], $power['Grid']) && $power['House'] > 0) {
            $power['Autarky'] = 100 * max(0, $power['House'] - max(0, $power['Grid'])) / $power['House'];
        }
        $updated = 0;
        $position = 10;
        foreach ($fields as $ident => $name) {
            $value = $power[$ident] ?? null;
            if (is_numeric($value)) {
                $this->RegisterVariableFloat($ident, $name, '', $position);
                if (str_starts_with($ident, 'AccessoryOverview_')) {
                    IPS_SetHidden($this->GetIDForIdent($ident), false);
                }
                $this->SetValue($ident, (float) $value);
                $updated++;
            }
            $position += 10;
        }
        $current = $updated > 0;
        $status = $current ? 'RSCP-Messwerte aktualisiert.' : 'Keine aktuellen Messwerte für diese Auswahl.';
        if ($kind === 'PVI' && $target !== 'all' && !$current) {
            $status = 'Keine AC-Phasenwerte. RSCP-Ziel und Wechselrichterindex prüfen.';
        }
        $this->SetValue('Current', $current);
        $this->SetValue('Status', $status);
        if ($kind === 'overview') {
            $this->RegisterVariableString('EnergyFlow', 'Energiefluss', '~HTMLBox', 100);
            $html = \E3DCConnector\EnergyFlowTile::render($power, $power['Autarky'] ?? null,
                isset($power['SOC']) ? (float) $power['SOC'] : null, null, $status,
                $this->ReadPropertyString('Theme'), '');
            if ($this->GetValue('EnergyFlow') !== $html) {
                $this->SetValue('EnergyFlow', $html);
            }
        }
    }

    /** Display each endpoint and index separately to avoid adding overlapping power meters. */
    private function accessoryOverview(string $kind, array $accessories): array
    {
        $detail = $kind === 'wallbox' ? 'WB' : $kind;
        $labels = ['farm' => 'Farmcontroller', 'main' => 'Hauptgerät', 'peer' => 'Zweites Farmgerät'];
        $values = [];
        $fields = [];
        foreach ($accessories as $key => $response) {
            [$target, $reportedKind, $index] = explode(':', $key);
            if ($reportedKind !== $detail || !isset($labels[$target])) {
                continue;
            }
            $phases = $detail === 'PVI' ? $response : $this->collectPhases($response);
            if ($phases === []) {
                continue;
            }
            $phases['PowerTotal'] = array_sum($phases);
            foreach (self::FIELDS[$detail] as $ident => $name) {
                if (isset($phases[$ident])) {
                    $variable = 'AccessoryOverview_' . $detail . '_' . $target . '_' . $index . '_' . $ident;
                    $values[$variable] = $phases[$ident];
                    $fields[$variable] = $labels[$target] . ' ' . $index . ' – ' . $name;
                }
            }
        }
        return [$values, $fields];
    }

    private function collectPhases(array $data): array
    {
        $result = [];
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $result += $this->collectPhases($value);
            } elseif (is_numeric($value) && preg_match('/^(?:WB_)?PM_POWER_L([123])(?: \(W\))?$/D', $field, $match)) {
                $result['PowerL' . $match[1]] = (float) $value;
            }
        }
        return $result;
    }
}
