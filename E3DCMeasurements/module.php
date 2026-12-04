<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/EnergyFlowTile.php';

class E3DCMeasurements extends IPSModule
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
        $this->updateMeasurements([]);
        if ($this->HasActiveParent()) {
            $reply = $this->SendDataToParent(json_encode(['DataID' => '{52F4A911-7B99-46ED-B7EF-24E203F91619}']));
            $snapshot = is_string($reply) ? (json_decode($reply, true)['snapshot'] ?? []) : [];
            if (is_array($snapshot)) {
                $this->updateMeasurements($snapshot);
            }
        }
    }

    public function ReceiveData($JSONString)
    {
        $message = json_decode($JSONString, true);
        if (($message['DataID'] ?? '') === '{1FE755F3-0303-4986-A350-855E2C2B7712}' && is_array($message['Snapshot'] ?? null)) {
            $this->updateMeasurements($message['Snapshot']);
        }
    }

    private function updateMeasurements(array $snapshot): void
    {
        $kind = $this->ReadPropertyString('Kind');
        $target = $this->ReadPropertyString('Target');
        $power = $snapshot['samples'][$target] ?? [];
        if (in_array($kind, ['PM', 'WB', 'PVI'], true)) {
            $key = $target . ':' . $kind . ':' . $this->ReadPropertyInteger('Index');
            $power = $this->phaseValues($snapshot['accessories'][$key] ?? []);
        }
        if (isset($power['House'], $power['Grid']) && $power['House'] > 0) {
            $power['Autarky'] = 100 * max(0, $power['House'] - max(0, $power['Grid'])) / $power['House'];
        }
        $fields = self::FIELDS[$kind] ?? [];
        $updated = 0;
        $position = 10;
        foreach ($fields as $ident => $name) {
            $value = $power[$ident] ?? null;
            if (is_numeric($value)) {
                $this->RegisterVariableFloat($ident, $name, '', $position);
                $this->SetValue($ident, (float) $value);
                $updated++;
            }
            $position += 10;
        }
        $current = $updated > 0;
        $status = $current ? 'RSCP-Messwerte aktualisiert.' : 'Keine aktuellen Messwerte für diese Auswahl.';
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

    private function phaseValues(array $response): array
    {
        $phases = $this->collectPhases($response);
        if ($phases !== []) {
            $phases['PowerTotal'] = array_sum($phases);
        }
        return $phases;
    }

    private function collectPhases(array $data): array
    {
        $result = [];
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                if (preg_match('/^PVI_AC_POWER(?: \(W\))?(?: #\d+)?$/D', $field)
                    && is_numeric($value['PVI_INDEX'] ?? null) && is_numeric($value['PVI_VALUE'] ?? null)) {
                    $index = (int) $value['PVI_INDEX'];
                    if ($index >= 0 && $index < 3) {
                        $result['PowerL' . ($index + 1)] = (float) $value['PVI_VALUE'];
                    }
                } else {
                    $result += $this->collectPhases($value);
                }
            } elseif (is_numeric($value) && preg_match('/^(?:WB_)?PM_POWER_L([123])(?: \(W\))?$/D', $field, $match)) {
                $result['PowerL' . $match[1]] = (float) $value;
            }
        }
        return $result;
    }
}
