<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/EnergyFlowTile.php';
require_once __DIR__ . '/../libs/IpsViewEnergyFlow.php';

class E3DCDevice extends IPSModule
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
        $this->RegisterPropertyString('EnergyFlowCss', '');
        $this->RegisterPropertyInteger('VisualizationMeter', 0);
        $this->RegisterPropertyString('VisualizationMeterName', 'Zusatzverbrauch');
        $this->RegisterPropertyBoolean('ExposeDeviceDetails', false);
        $this->RegisterPropertyBoolean('AllowBatteryWrites', false);
        $this->RegisterPropertyInteger('ForecastSource', 0);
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
        $vehicle = @IPS_GetObjectIDByIdent('ChargingVehicleId', $this->InstanceID);
        if ($vehicle !== false && IPS_VariableExists($vehicle)) {
            IPS_SetHidden($vehicle, $kind !== 'WB');
        }
        if (!$this->ReadPropertyBoolean('ExposeDeviceDetails')) {
            unset($selected['PowerL1'], $selected['PowerL2'], $selected['PowerL3']);
        }
        $details = @IPS_GetObjectIDByIdent('RscpDeviceDetails', $this->InstanceID);
        if ($details !== false && IPS_VariableExists($details)) {
            IPS_SetHidden($details, !$this->ReadPropertyBoolean('ExposeDeviceDetails'));
        }
        // Remove the obsolete visualization variable from devices previously used as an energy overview.
        $flow = @IPS_GetObjectIDByIdent('EnergyFlow', $this->InstanceID);
        if ($flow !== false && IPS_VariableExists($flow)) {
            if ($kind === 'overview') {
                IPS_SetHidden($flow, false);
            } else {
                $this->UnregisterVariable('EnergyFlow');
            }
        }
        foreach (array_keys(array_merge(...array_values(self::FIELDS))) as $ident) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id !== false && IPS_VariableExists($id)) {
                IPS_SetHidden($id, !isset($selected[$ident]));
            }
        }
        // Keep archived variables when changing view, but hide unrelated accessory readings.
        foreach (IPS_GetChildrenIDs($this->InstanceID) as $id) {
            if (IPS_VariableExists($id) && str_starts_with(IPS_GetObject($id)['ObjectIdent'], 'AccessoryOverview_')) {
                IPS_SetHidden($id, true);
            }
        }
        if ($kind !== 'overview') {
            $this->visualizationMeter([], null);
            $this->SetBuffer('VisualizationMeterCurrent', '');
        }
        // Use the available snapshot on reconfiguration instead of publishing an empty one first.
        $snapshot = [];
        if ($this->HasActiveParent()) {
            $reply = $this->SendDataToParent(json_encode(['DataID' => '{52F4A911-7B99-46ED-B7EF-24E203F91619}']));
            $snapshot = is_string($reply) ? (json_decode($reply, true)['snapshot'] ?? []) : [];
        }
        $snapshot = is_array($snapshot) ? $snapshot : [];
        $this->applyBatteryCapacity($snapshot);
        $this->publishSolarForecast();
        $this->updateMeasurements($snapshot);
    }

    public function GetConfigurationForm(): string
    {
        $form = json_decode(file_get_contents(__DIR__ . '/form.json'), true, 512, JSON_THROW_ON_ERROR);
        $visibility = $this->deviceFormVisibility($this->ReadPropertyString('Kind'), $this->ReadPropertyString('Target'));
        foreach (['elements', 'actions'] as $section) {
            foreach ($form[$section] as &$field) {
                if (isset($visibility[$field['name'] ?? ''])) {
                    $field['visible'] = $visibility[$field['name']];
                }
                foreach ($field['items'] ?? [] as $index => $item) {
                    if (isset($visibility[$item['name'] ?? ''])) {
                        $field['items'][$index]['visible'] = $visibility[$item['name']];
                    }
                }
            }
            unset($field);
        }
        return json_encode($form, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function UpdateBatteryCapacityField(string $kind, string $target): void
    {
        foreach ($this->deviceFormVisibility($kind, $target) as $name => $visible) {
            $this->UpdateFormField($name, 'visible', $visible);
        }
    }

    private function deviceFormVisibility(string $kind, string $target): array
    {
        $singleBattery = $this->hasManualBatteryCapacity($kind, $target);
        return [
            'BatteryCapacityKWh' => $singleBattery,
            'VisualizationSettings' => $kind === 'overview',
            'IpsViewAction' => $kind === 'overview',
            'ForecastSettings' => $kind === 'overview',
            'AllowBatteryWrites' => $kind === 'battery',
            'BatteryChargeSettings' => $singleBattery,
            'NamedIdleSettings' => $kind === 'battery',
            'NamedIdleTarget' => $kind === 'battery' && !$singleBattery
        ];
    }

    public function WriteBatterySetting(string $setting, int $value): string
    {
        return $this->sendBatteryCommand('', ['setting' => $setting, 'value' => $value]);
    }

    public function WriteBatteryIdlePeriod(string $target, int $type, int $day, bool $active, string $start, string $end): string
    {
        return $this->sendBatteryCommand($target, ['period' => [$type, $day, $active, $start, $end]]);
    }

    public function WriteNamedBatteryIdlePeriod(string $target, string $name, int $type, int $days, bool $active, string $start, string $end): string
    {
        return $this->sendBatteryCommand($target, ['namedPeriod' => compact('name', 'type', 'days', 'active', 'start', 'end')]);
    }

    public function DeleteNamedBatteryIdlePeriod(string $selection): string
    {
        $selected = json_decode($selection, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($selected) || !in_array($selected['target'] ?? '', ['main', 'peer'], true)
            || !is_array($selected['entry'] ?? null)) {
            throw new RuntimeException('Bitte einen Eintrag zum Löschen wählen.');
        }
        return $this->sendBatteryCommand($selected['target'], ['deleteNamedPeriod' => $selected['entry']]);
    }

    public function LoadNamedBatteryIdlePeriods(string $target): void
    {
        $this->UpdateFormField('NamedIdleWrite', 'enabled', false);
        $this->UpdateFormField('NamedIdleDelete', 'enabled', false);
        $deleteOptions = [['caption' => 'Bitte wählen', 'value' => '']];
        $this->UpdateFormField('NamedIdleDeleteSelection', 'value', '');
        $this->UpdateFormField('NamedIdleDeleteSelection', 'options', json_encode($deleteOptions, JSON_THROW_ON_ERROR));
        $this->UpdateFormField('NamedIdleList', 'values', '[]');
        try {
            if (!$this->HasActiveParent()) {
                throw new RuntimeException('Der RSCP-Splitter ist nicht aktiv.');
            }
            $splitter = IPS_GetInstance($this->InstanceID)['ConnectionID'];
            $reply = E3DCS_GetNamedBatteryIdlePeriods($splitter, $this->InstanceID, $target);
            $records = json_decode($reply, true, 512, JSON_THROW_ON_ERROR);
            $rows = [];
            foreach ($records['periods'] as $member => $entries) {
                foreach ($entries as $entry) {
                    $days = [];
                    foreach (['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'] as $day => $label) {
                        if ($entry['days'] & (1 << $day)) {
                            $days[] = $label;
                        }
                    }
                    $rows[] = [
                        'Device' => $member === 'main' ? 'Hauptgerät' : 'Zweites Farmgerät',
                        'Description' => $entry['name'] === '' ? 'Ohne Beschreibung' : $entry['name'],
                        'Type' => $entry['type'] === 0 ? 'Laden' : ($entry['type'] === 1 ? 'Entladen' : 'Typ ' . $entry['type']),
                        'Days' => implode(', ', $days),
                        'Window' => gmdate('H:i:s', $entry['start']) . '–' . gmdate('H:i:s', $entry['end']),
                        'Active' => $entry['active'] ? 'Ja' : 'Nein'
                    ];
                    $row = $rows[array_key_last($rows)];
                    $deleteOptions[] = [
                        'caption' => implode(' · ', [$row['Device'], $row['Description'], $row['Type'], $row['Days'], $row['Window'], 'Aktiv: ' . $row['Active']]),
                        'value' => json_encode(['target' => $member, 'entry' => $entry], JSON_THROW_ON_ERROR)
                    ];
                }
            }
            $this->UpdateFormField('NamedIdleDeleteSelection', 'options', json_encode($deleteOptions, JSON_THROW_ON_ERROR));
            $this->UpdateFormField('NamedIdleDelete', 'enabled', $rows !== [] && $this->ReadPropertyBoolean('AllowBatteryWrites'));
            $this->UpdateFormField('NamedIdleList', 'values', json_encode($rows, JSON_THROW_ON_ERROR));
            $status = [];
            foreach ($records['errors'] as $member => $message) {
                $status[] = ($member === 'main' ? 'Hauptgerät' : 'Zweites Farmgerät') . ' – ' . $message;
            }
            $this->UpdateFormField('NamedIdleStatus', 'caption', $status !== [] ? implode(' | ', $status)
                : ($rows === [] ? 'Das Gerät meldet keine RSCP-V2-Sperrzeiten.' : 'Sperrzeiten vom Gerät gelesen.'));
            $this->UpdateFormField('NamedIdleWrite', 'enabled',
                $status === [] && $this->ReadPropertyBoolean('AllowBatteryWrites'));
        } catch (RuntimeException $error) {
            $this->UpdateFormField('NamedIdleStatus', 'caption', $error->getMessage());
        }
    }

    private function sendBatteryCommand(string $target, array $command): string
    {
        if (!$this->HasActiveParent()) {
            throw new RuntimeException('Der RSCP-Splitter ist nicht aktiv.');
        }
        $splitter = IPS_GetInstance($this->InstanceID)['ConnectionID'];
        return E3DCS_ApplyBatteryCommand($splitter, $this->InstanceID, $target, json_encode($command, JSON_THROW_ON_ERROR));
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
            $this->publishSolarForecast();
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
        $showDetails = $this->ReadPropertyBoolean('ExposeDeviceDetails');
        $updated = 0;
        $position = 10;
        foreach ($fields as $ident => $name) {
            $value = $power[$ident] ?? null;
            if (($showDetails || !preg_match('/(?:^|_)PowerL[123]$/D', $ident)) && is_numeric($value)) {
                $this->RegisterVariableFloat($ident, $name, '', $position);
                if (str_starts_with($ident, 'AccessoryOverview_')) {
                    IPS_SetHidden($this->GetIDForIdent($ident), false);
                }
                $this->SetValue($ident, (float) $value);
                $updated++;
            }
            $position += 10;
        }
        if ($kind === 'WB') {
            $session = $response['Wallbox-Sitzung'] ?? [];
            $id = $session['WB_SESSION_VEHICLE_ID'] ?? null;
            // Publish an ID only when the device explicitly reports an open session.
            $vehicle = ($session['WB_SESSION_END_TIME'] ?? null) === 0
                && is_int($session['WB_SESSION_START_TIME'] ?? null) && $session['WB_SESSION_START_TIME'] > 0
                && (is_string($id) || is_int($id)) && trim((string) $id) !== '0'
                ? trim((string) $id) : '';
            $variable = @IPS_GetObjectIDByIdent('ChargingVehicleId', $this->InstanceID);
            if ($vehicle !== '' || ($variable !== false && IPS_VariableExists($variable))) {
                $this->RegisterVariableString('ChargingVehicleId', 'Fahrzeug-ID beim letzten Sitzungsabruf', '', 90);
                $this->SetValue('ChargingVehicleId', $vehicle);
            }
        }
        if ($showDetails) {
            $this->publishDeviceDetails($kind, $target, $primary, $snapshot);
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
            $meterKey = $snapshot['visualizationMeters'][$target === 'all' ? $primary : $target] ?? '';
            $phases = $this->collectPhases($snapshot['accessories'][$meterKey] ?? []);
            $automaticPower = $phases === [] ? null : array_sum($phases);
            $meter = $this->visualizationMeter($power, $automaticPower);
            $this->SetBuffer('VisualizationMeterCurrent', $meter === null ? '' : $meter[2]);
            $html = \E3DCConnector\EnergyFlowTile::render($power, $power['Autarky'] ?? null,
                isset($power['SOC']) ? (float) $power['SOC'] : null, $meter, $status,
                $this->ReadPropertyString('Theme'), $this->ReadPropertyString('EnergyFlowCss'));
            if ($this->GetValue('EnergyFlow') !== $html) {
                $this->SetValue('EnergyFlow', $html);
            }
        }
    }

    /** Publish only RSCP replies for this instance's selected target and device class. */
    private function publishDeviceDetails(string $kind, string $target, string $primary, array $snapshot): void
    {
        if (!array_key_exists('deviceDetails', $snapshot)) {
            return;
        }
        $group = match ($kind) {
            'overview' => 'EMS',
            'battery' => 'BAT',
            'wallbox' => 'WB',
            default => $kind
        };
        $accessory = in_array($group, ['PM', 'WB', 'PVI'], true);
        $source = $snapshot['deviceDetails'] + ($snapshot['accessories'] ?? []);
        $details = [];
        foreach ($source as $key => $record) {
            [$device, $type, $index] = explode(':', $key);
            if ($type !== $group || ($target !== 'all' && $device !== $target)
                || ($target === 'all' && !$accessory && $device !== $primary)
                || ($target !== 'all' && $kind !== 'wallbox' && (int) $index !== $this->ReadPropertyInteger('Index'))
                || $record === []) {
                continue;
            }
            $details[$key] = $record;
        }
        if ($details !== []) {
            $this->RegisterVariableString('RscpDeviceDetails', 'Gerätedetails und RSCP-Rohdaten', '', 9000);
            IPS_SetHidden($this->GetIDForIdent('RscpDeviceDetails'), false);
            $this->SetValue('RscpDeviceDetails', json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
        } else {
            $id = @IPS_GetObjectIDByIdent('RscpDeviceDetails', $this->InstanceID);
            if ($id !== false && IPS_VariableExists($id)) {
                $this->SetValue('RscpDeviceDetails', '');
            }
        }
    }

    private function publishSolarForecast(): void
    {
        $source = $this->ReadPropertyInteger('ForecastSource');
        $configured = $this->ReadPropertyString('Kind') === 'overview' && $source > 0;
        foreach (['SolarForecast', 'SolarForecastAvailable'] as $ident) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id !== false && IPS_VariableExists($id)) {
                IPS_SetHidden($id, !$configured);
            }
        }
        if (!$configured) {
            return;
        }
        $this->RegisterVariableFloat('SolarForecast', 'Solarprognose heute (kWh)', '', 110);
        $this->RegisterVariableBoolean('SolarForecastAvailable', 'Solarprognose verfügbar', '', 120);
        $value = IPS_VariableExists($source) && IPS_GetParent($source) !== $this->InstanceID ? GetValue($source) : null;
        $valid = (is_float($value) || is_int($value)) && is_finite($value) && $value >= 0;
        $this->SetValue('SolarForecastAvailable', $valid);
        if ($valid) {
            $this->SetValue('SolarForecast', (float) $value);
        }
    }

    /** The selected submeter is already included in the system's consumption reading. */
    private function visualizationMeter(array $power, ?float $automaticPower): ?array
    {
        $source = $this->ReadPropertyInteger('VisualizationMeter');
        $validSource = $source > 0 && IPS_VariableExists($source) && IPS_GetParent($source) !== $this->InstanceID;
        $value = $source === 0 ? $automaticPower : ($validSource ? GetValue($source) : null);
        $valid = (is_int($value) || is_float($value)) && is_finite($value) && $value >= 0 && isset($power['House']);
        if ($valid) {
            $this->RegisterVariableFloat('HouseWithoutMeter', 'Hausverbrauch ohne Zusatzverbrauch (W)', '', 130);
            $this->RegisterVariableFloat('VisualizationMeterPower', 'Zusatzverbrauch (W)', '', 140);
            $this->SetValue('HouseWithoutMeter', max(0.0, $power['House'] - $value));
            $this->SetValue('VisualizationMeterPower', (float) $value);
        }
        foreach (['HouseWithoutMeter', 'VisualizationMeterPower'] as $ident) {
            $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($id !== false && IPS_VariableExists($id)) {
                IPS_SetHidden($id, !$valid);
            }
        }
        if (!$valid) {
            return null;
        }
        $name = trim($this->ReadPropertyString('VisualizationMeterName')) ?: 'Zusatzverbrauch';
        return [$this->GetIDForIdent('VisualizationMeterPower'), (float) $value, $name];
    }

    /** Create an editable native IPSView using this instance's live variables. */
    public function CreateIpsView(): string
    {
        if ($this->ReadPropertyString('Kind') !== 'overview') {
            return 'IPSView ist für Energieübersichten verfügbar.';
        }
        if (!defined('MEDIATYPE_IPSVIEW')) {
            return 'Dieser Symcon-Server unterstützt den Medientyp IPSView nicht.';
        }
        $lock = 'E3DCM.IpsView.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 0)) {
            return 'Die IPSView wird bereits angelegt.';
        }
        try {
            $ident = 'IpsViewEnergyFlow';
            $existing = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
            if ($existing !== false && (!IPS_MediaExists($existing)
                || IPS_GetMedia($existing)['MediaType'] !== MEDIATYPE_IPSVIEW)) {
                return 'Die Kennung für die IPSView ist bereits belegt.';
            }
            $ids = [];
            foreach (['PV' => 'PV', 'Grid' => 'Grid', 'Battery' => 'Battery', 'Wallbox' => 'WallboxPower',
                'Consumption' => 'House', 'SOC' => 'SOC', 'Autarky' => 'Autarky'] as $part => $variable) {
                $id = @IPS_GetObjectIDByIdent($variable, $this->InstanceID);
                $ids[$part] = $id !== false && IPS_VariableExists($id) ? $id : 0;
            }
            if (!$ids['PV'] || !$ids['Grid'] || !$ids['Consumption']) {
                return 'Zuerst Live-Werte der Energieübersicht auslesen.';
            }

            $meterName = $this->GetBuffer('VisualizationMeterCurrent') ?: null;
            if ($meterName !== null) {
                $ids['Meter'] = $this->GetIDForIdent('VisualizationMeterPower');
                $ids['House'] = $this->GetIDForIdent('HouseWithoutMeter');
            }
            if ($existing !== false) {
                $name = IPS_GetName($existing);
                $content = \E3DCConnector\IpsViewEnergyFlow::render($existing, $name, $ids, $meterName);
                return IPS_SetMediaContent($existing, base64_encode($content))
                    ? 'Die Modul-IPSView wurde erneuert (Objekt-ID ' . $existing . ').'
                    : 'Die Modul-IPSView konnte nicht erneuert werden.';
            }
            $media = IPS_CreateMedia(MEDIATYPE_IPSVIEW);
            if ($media <= 0) {
                return 'Das IPSView-Medienobjekt konnte nicht angelegt werden.';
            }
            $name = 'E3/DC Energiefluss';
            $saved = false;
            try {
                $content = \E3DCConnector\IpsViewEnergyFlow::render($media, $name, $ids, $meterName);
                $saved = IPS_SetMediaFile($media, 'media/' . $media . '.ipsView', false)
                    && IPS_SetMediaContent($media, base64_encode($content))
                    && IPS_SetName($media, $name)
                    && IPS_SetParent($media, $this->InstanceID)
                    && IPS_SetIdent($media, $ident);
            } finally {
                if (!$saved) {
                    IPS_DeleteMedia($media, true);
                }
            }
            return $saved ? 'IPSView wurde unter dieser Instanz angelegt (Objekt-ID ' . $media . ').'
                : 'Die IPSView konnte nicht gespeichert werden.';
        } finally {
            IPS_SemaphoreLeave($lock);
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
