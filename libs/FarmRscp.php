<?php

declare(strict_types=1);

namespace E3DCConnector;

use E3DCConnector\Crypto\Rijndael;
use RuntimeException;

require_once __DIR__ . '/RscpDetailCatalog.php';
require_once __DIR__ . '/Rijndael/Base.php';
require_once __DIR__ . '/Rijndael/Rijndael.php';

final class FarmRscp
{
    private const BLOCK_SIZE = 32;
    private const HEADER_SIZE = 18;
    private const AUTH_REQUEST = 0x00000001;
    private const AUTH_RESPONSE = 0x00800001;
    private const DAY_REQUEST = 0x06000100;
    private const DAY_RESPONSE = 0x06800100;
    private const DAY_SUM = 0x06800010;
    private const DAY_ENERGY_TAGS = [
        0x06800002 => 'DB_BAT_POWER_IN',
        0x06800003 => 'DB_BAT_POWER_OUT',
        0x06800004 => 'DB_DC_POWER',
        0x06800005 => 'DB_GRID_POWER_IN',
        0x06800006 => 'DB_GRID_POWER_OUT',
        0x06800007 => 'DB_CONSUMPTION',
        0x06800008 => 'DB_PM_0_POWER',
        0x06800009 => 'DB_PM_1_POWER',
        0x0680000C => 'DB_CONSUMED_PRODUCTION',
        0x0680000E => 'DB_PRODUCTION_POWER',
    ];
    private const CONTAINER = 0x0E;
    private const ERROR = 0xFF;

    private Rijndael $cipher;
    private string $sendIV;
    private string $receiveIV;

    public function __construct(private readonly string $key)
    {
        if ($key === '' || strlen($key) > self::BLOCK_SIZE) {
            throw new RuntimeException('RSCP-Schlüssel muss 1 bis 32 Bytes lang sein.');
        }
        $this->cipher = new Rijndael(Rijndael::MODE_CBC);
        $this->cipher->setPreferredEngine(Rijndael::ENGINE_INTERNAL);
        $this->cipher->setBlockLength(256);
        $this->cipher->setKeyLength(256);
        $this->cipher->setKey(str_pad($key, self::BLOCK_SIZE, "\xFF"));
        $this->cipher->disablePadding();
    }

    /** Read the database day sum as raw, named RSCP energy fields in Wh. */
    public function readDayEnergyWh(string $host, int $port, string $user, string $password, int $day): array
    {
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            $period = self::element(0x06000101, 0x09, pack('P', $day))
                . self::element(0x06000102, 0x09, pack('P', 86400))
                . self::element(0x06000103, 0x09, pack('P', 86400));
            $answer = $this->exchange($socket, self::element(self::DAY_REQUEST, self::CONTAINER, $period));
            $sum = $answer[self::DAY_RESPONSE][1][self::DAY_SUM] ?? null;
            if (($sum[0] ?? null) !== self::CONTAINER) {
                throw new RuntimeException('RSCP lieferte keine Tagessummen.');
            }
            $energy = [];
            foreach (self::DAY_ENERGY_TAGS as $tag => $name) {
                $element = $sum[1][$tag] ?? null;
                if ($element === null) {
                    continue;
                }
                $value = self::decodeEnergy($element);
                if ($value !== null) {
                    $energy[$name] = $value;
                }
            }
            return $energy;
        } finally {
            fclose($socket);
        }
    }

    private const LIVE_TAGS = [1 => 'PV', 2 => 'Battery', 3 => 'House', 4 => 'Grid', 5 => 'External',
        6 => 'Autarky', 7 => 'SelfConsumption', 8 => 'SOC', 31 => 'WallboxPower', 32 => 'WallboxSolar'];

    /**
     * Read supported live EMS tags. The live-only path returns the flat sample;
     * the specification path additionally returns installed capacity and read diagnostics.
     */
    public function readDevice(string $host, int $port, string $user, string $password, bool $includeSpecification = true): array
    {
        $socket = $this->openSession($host, $port, $user, $password);
        $session = $this;
        $live = [];
        $liveError = '';
        try {
            $request = '';
            foreach (self::LIVE_TAGS as $offset => $name) {
                $request .= self::element(0x01000000 + $offset, 0, '');
            }
            try {
                $live = self::decodeLiveValues($this->exchange($socket, $request));
            } catch (RuntimeException $error) {
                $liveError = $error->getMessage();
            }

            if (!isset($live['PV'], $live['Battery'], $live['House'], $live['Grid'])) {
                // Some endpoints close the connection or send separate frames for a bundled request.
                // Reconnect first so unread bundled responses cannot be mistaken for single responses.
                fclose($socket);
                $socket = null;
                $session = new self($this->key);
                try {
                    $socket = $session->openSession($host, $port, $user, $password);
                    foreach ([1, 2, 3, 4, 8] as $offset) {
                        if (isset($live[self::LIVE_TAGS[$offset]])) {
                            continue;
                        }
                        $reply = $session->exchange($socket, self::element(0x01000000 + $offset, 0, ''));
                        $live += self::decodeLiveValues($reply);
                    }
                } catch (RuntimeException $error) {
                    $liveError = $error->getMessage();
                    if ($socket !== null) {
                        fclose($socket);
                        $socket = null;
                    }
                }
            }

            if (!$includeSpecification) {
                if ($live === [] && $liveError !== '') {
                    throw new RuntimeException($liveError);
                }
                return $live;
            }
            if ($socket === null) {
                $session = new self($this->key);
                try {
                    $socket = $session->openSession($host, $port, $user, $password);
                } catch (RuntimeException $error) {
                    return ['live' => $live, 'liveError' => $liveError, 'specification' => [], 'batteryError' => $error->getMessage()];
                }
            }
            return ['live' => $live, 'liveError' => $liveError] + $session->readSpecification($socket);
        } finally {
            if ($socket !== null) {
                fclose($socket);
            }
        }
    }

    private static function decodeLiveValues(array $answer): array
    {
        $live = [];
        foreach (self::LIVE_TAGS as $offset => $name) {
            $element = $answer[0x01800000 + $offset] ?? null;
            $value = $element === null ? null : self::decodeEnergy($element);
            if ($value !== null && $value >= -2147483648 && $value <= 2147483647
                && (!in_array($name, ['SOC', 'Autarky', 'SelfConsumption'], true) || ($value >= 0 && $value <= 100))) {
                $live[$name] = (int) round($value);
            }
        }
        return $live;
    }

    public function readLiveValues(string $host, int $port, string $user, string $password): array
    {
        return $this->readDevice($host, $port, $user, $password, false);
    }

    public function readDetails(string $host, int $port, string $user, string $password, string $group, int $index): array
    {
        if (!isset(RscpDetailCatalog::REQUESTS[$group]) || !in_array($group, ['INFO', 'EMS', 'DCDC', 'BAT', 'PVI', 'PM', 'WB'], true)
            || $index < 0 || $index > 255) {
            throw new RuntimeException('Ungültige RSCP-Datengruppe oder Index.');
        }
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            $payload = '';
            foreach (RscpDetailCatalog::REQUESTS[$group] as $tag) {
                $payload .= self::element($tag, 0, '');
            }
            if ($group === 'EMS' || $group === 'INFO') {
                return self::describe($this->exchange($socket, $payload));
            }
            [$request, $indexType] = ['BAT' => [0x03040000, 5], 'DCDC' => [0x04040000, 5], 'PVI' => [0x02040000, 5],
                'PM' => [0x05040000, 5], 'WB' => [0x0E040000, 3]][$group];
            $prefix = self::element($request + 1, $indexType, pack($indexType === 3 ? 'C' : 'v', $index));
            $reply = $this->exchange($socket, self::element($request, self::CONTAINER, $prefix . $payload));
            $data = $reply[$request + 0x00800000] ?? null;
            if (($data[0] ?? null) !== self::CONTAINER) {
                return self::describe($reply);
            }
            $more = '';
            if ($group === 'BAT') {
                $more = self::indexedRequests($data[1], 0x0380000D, 64, 5, RscpDetailCatalog::REQUESTS['DCB']);
            } elseif ($group === 'PVI') {
                $more = self::indexedRequests($data[1], 0x028AC000, 3, 3, RscpDetailCatalog::REQUESTS['PVI_AC'])
                    . self::indexedRequests($data[1], 0x028DC000, 16, 3, RscpDetailCatalog::REQUESTS['PVI_DC'])
                    . self::indexedRequests($data[1], 0x02800101, 64, 3, [0x02000100]);
            }
            $described = self::describe($reply);
            if ($group === 'WB') {
                try {
                    $sessionReply = $this->exchange($socket, self::element($request, self::CONTAINER,
                        $prefix . self::element(0x0E00002C, 0, '')));
                    $session = $sessionReply[0x0E840000][1][0x0E80002C] ?? null;
                    if (($session[0] ?? null) === self::CONTAINER) {
                        // Never forward authentication data or signed receipts from the session.
                        $publicTags = [0x0E741025, 0x0E741026, 0x0E741027, 0x0E741028, 0x0E74102A,
                            0x0E74102B, 0x0E74102F];
                        $fields = self::describe(array_intersect_key($session[1], array_fill_keys($publicTags, true)));
                        $described['Wallbox-Sitzung'] = $fields;
                    }
                } catch (RuntimeException $error) {
                    $described['Status Sitzungsabfrage'] = $error->getMessage();
                }
            }

            if ($more !== '') {
                try {
                    $extra = $this->exchange($socket, self::element($request, self::CONTAINER, $prefix . $more));
                    $described['Details je Modul, Phase oder String'] = self::describe($extra);
                } catch (RuntimeException $error) {
                    $described['Status Detailabfrage'] = $error->getMessage();
                }
            }
            return $described;
        } finally {
            fclose($socket);
        }
    }

    private static function indexedRequests(array $reply, int $countTag, int $maximum, int $type, array $tags): string
    {
        $count = isset($reply[$countTag]) ? (int) self::decodeEnergy($reply[$countTag]) : 0;
        $payload = '';
        for ($index = 0; $index < min($count, $maximum); $index++) {
            foreach ($tags as $tag) {
                $payload .= self::element($tag, $type, pack($type === 3 ? 'C' : 'v', $index));
            }
        }
        return $payload;
    }

    private static function describe(array $elements): array
    {
        $result = [];
        foreach ($elements as $key => [$type, $data]) {
            $tag = $key & 0xFFFFFFFF;
            $position = $key >> 32;
            $label = RscpDetailCatalog::FIELDS[$tag] ?? sprintf('0x%08X', $tag);
            if ($position > 0) {
                $label .= ' #' . ($position + 1);
            }
            if ($type === self::ERROR) {
                $label .= ' – Fehler';
            }
            $value = match ($type) {
                self::CONTAINER => self::describe($data),
                self::ERROR => ['RSCP-Fehler' => strlen($data) === 4 ? unpack('V', $data)[1] : -1],
                1 => strlen($data) === 1 ? ord($data) !== 0 : null,
                0x0D => rtrim($data, "\0"),
                0x0C, 0x10 => bin2hex($data),
                0x0F => strlen($data) === 12 ? unpack('P', $data)[1] : null,
                default => self::decodeEnergy([$type, $data])
            };
            if ($value !== null && $value !== []) {
                $result[$label] = $value;
            }
        }
        return $result;
    }

    /** Read indexed AC power without depending on the advertised phase count. */
    public function readInverterPhasePowers(string $host, int $port, string $user, string $password, int $index): array
    {
        if ($index < 0 || $index > 254) {
            throw new RuntimeException('Ungültiger Wechselrichterindex.');
        }
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            $device = self::element(0x02040001, 5, pack('v', $index));
            $result = [];
            for ($phase = 0; $phase < 3; $phase++) {
                // Both the inverter index and the requested phase use UInt16.
                $request = self::element(0x020AC001, 5, pack('v', $phase));
                $reply = $this->exchange($socket, self::element(0x02040000, self::CONTAINER, $device . $request));
                $container = $reply[0x02840000] ?? null;
                if (($container[0] ?? null) !== self::CONTAINER) {
                    continue;
                }
                $power = $container[1][0x028AC001] ?? null;
                if (($power[0] ?? null) !== self::CONTAINER) {
                    continue;
                }
                $indexField = $power[1][0x02040001] ?? null;
                $valueField = $power[1][0x02040005] ?? null;
                $reportedPhase = $indexField === null ? $phase : self::decodeEnergy($indexField);
                $watts = $valueField === null ? null : self::decodeEnergy($valueField);
                if ($reportedPhase === $phase && (is_int($watts) || is_float($watts)) && is_finite($watts)) {
                    $result['PowerL' . ($phase + 1)] = (float) $watts;
                }
            }
            return $result;
        } finally {
            fclose($socket);
        }
    }

    public function readAccessoryInventory(string $host, int $port, string $user, string $password): array
    {
        $entries = [];
        $warnings = [];
        $completedGroups = [];
        foreach (['PM', 'PVI', 'WB'] as $group) {
            $session = new self($this->key);
            $groupEntries = [];
            try {
                $socket = $session->openSession($host, $port, $user, $password);
                try {
                    $session->scanAccessoryGroup($socket, $group, $groupEntries);
                    $completedGroups[] = $group;
                } finally {
                    fclose($socket);
                }
            } catch (RuntimeException $error) {
                $warnings[$group . ': ' . $error->getMessage()] = true;
            }
            $entries = array_merge($entries, $groupEntries);
        }
        return ['entries' => $entries, 'completedGroups' => $completedGroups, 'warning' => implode(' ', array_keys($warnings))];
    }

    private function scanAccessoryGroup($socket, string $group, array &$entries): void
    {
        if ($group === 'WB') {
            $response = $this->exchange($socket, self::element(0x0E04101C, 0, ''))[0x0E84101C] ?? null;
            $this->checkAccessoryReply($response);
            if ($response[0] !== self::CONTAINER) {
                return;
            }
            $seen = [];
            foreach ($response[1] as $key => $element) {
                if (($key & 0xFFFFFFFF) !== 0x0E040001) {
                    continue;
                }
                $index = self::decodeEnergy($element);
                if (is_int($index) && $index >= 0 && $index < 255 && !isset($seen[$index])) {
                    $entries[] = ['WB', $index, 0];
                    $seen[$index] = true;
                }
            }
            return;
        }
        [$request, $metric] = $group === 'PM' ? [0x05040000, 0x05000014] : [0x02040000, 0x02000009];
        for ($index = 0; $index < 8; $index++) {
            $query = self::element($request + 1, 5, pack('v', $index)) . self::element($metric, 0, '');
            $reply = $this->exchange($socket, self::element($request, self::CONTAINER, $query));
            $container = $reply[$request + 0x00800000] ?? null;
            $this->checkAccessoryReply($container);
            $field = $container[0] === self::CONTAINER ? ($container[1][$metric + 0x00800000] ?? null) : $container;
            $this->checkAccessoryReply($field);
            $type = $field !== null ? self::decodeEnergy($field) : null;
            if (is_int($type) && $type > 0 && ($group !== 'PM' || $type !== 6)) {
                $entries[] = [$group, $index, $type];
            }
        }
    }

    private function checkAccessoryReply(?array $reply): void
    {
        if ($reply === null) {
            throw new RuntimeException('RSCP-Zubehörantwort fehlt.');
        }
        // Unsupported queries and absent indices are valid discovery results.
        if ($reply[0] === self::ERROR && !in_array($reply[1], [pack('V', 1), pack('V', 5), pack('V', 6), pack('V', 7)], true)) {
            throw new RuntimeException('RSCP-Zubehörabfrage wurde vom Gerät abgewiesen.');
        }
    }

    public function testAuthentication(string $host, int $port, string $user, string $password): void
    {
        fclose($this->openSession($host, $port, $user, $password));
    }

    public function readIdentity(string $host, int $port, string $user, string $password): array
    {
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            $reply = $this->exchange($socket, self::element(0x0A000001, 0, '') . self::element(0x0A000019, 0, ''));
            $serial = $reply[0x0A800001] ?? null;
            $firmware = $reply[0x0A800019] ?? null;
            return [
                'serial' => ($serial[0] ?? null) === 0x0D ? rtrim($serial[1], "\0") : '',
                'firmware' => ($firmware[0] ?? null) === 0x0D ? rtrim($firmware[1], "\0") : ''
            ];
        } finally {
            fclose($socket);
        }
    }

    public function writeSetting(string $host, int $port, string $user, string $password, string $setting, int $value): void
    {
        $specification = [
            'Leistungslimits' => [0x01000100, 1, 1, 0x01800100],
            'Ladelimit' => [0x01000101, 7, 100000, 0x01800101],
            'Entladelimit' => [0x01000102, 7, 100000, 0x01800102],
            'Entladeschwelle' => [0x01000103, 7, 100000, 0x01800103],
            'Stromsparen' => [0x01000104, 3, 1, 0x01800104],
            'Wetterbasiertes Laden' => [0x01000105, 3, 1, 0x01800105],
            'Wallbox priorisieren' => [0x01000078, 3, 1, 0],
            'Batterie zur Wallbox entladen' => [0x01000076, 3, 1, 0],
            'Manuelle Ladung (Wh)' => [0x0100008F, 7, 100000, 0],
            'Notstromtest starten' => [0x01000090, 1, 1, 0]
        ][$setting] ?? null;
        if ($specification === null || $value < 0 || $value > $specification[2]
            || (in_array($setting, ['Manuelle Ladung (Wh)', 'Notstromtest starten'], true) && $value === 0)) {
            throw new RuntimeException('Ungültige Einstellung oder Wert außerhalb des erlaubten Bereichs.');
        }
        [$tag, $type, , $resultTag] = $specification;
        $data = $setting === 'Wallbox priorisieren' ? 1 - $value : $value;
        $command = self::element($tag, $type, pack($type === 7 ? 'V' : 'C', $data));
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            if ($resultTag !== 0) {
                $response = $this->exchange($socket, self::element(0x0100008C, self::CONTAINER, $command))[0x0180008C] ?? null;
                $ack = ($response[0] ?? null) === self::CONTAINER ? ($response[1][$resultTag] ?? null) : null;
                $code = $ack !== null ? self::decodeEnergy($ack) : null;
                if ($code !== 0 && (!in_array($setting, ['Ladelimit', 'Entladelimit'], true) || $code !== 1)) {
                    throw new RuntimeException('Das E3/DC-Gerät hat die Einstellung nicht bestätigt.');
                }
            } else {
                $response = $this->exchange($socket, $command)[$tag + 0x00800000] ?? null;
                if ($response === null || $response[0] === self::ERROR
                    || ($tag === 0x0100008F && ($response[1] === '' || ord($response[1][0]) !== 1))) {
                    throw new RuntimeException('Das E3/DC-Gerät hat den Befehl nicht bestätigt.');
                }
            }
        } finally {
            fclose($socket);
        }
    }

    public function writeBatteryPower(string $host, int $port, string $user, string $password, int $watts, bool $automatic = false): void
    {
        if ($watts < -100000 || $watts > 100000) {
            throw new RuntimeException('Batterie-Sollleistung außerhalb des erlaubten Bereichs.');
        }
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            $mode = $automatic ? 0 : ($watts < 0 ? 2 : ($watts > 0 ? 3 : 1));
            $request = self::element(0x01000031, 3, chr($mode)) . self::element(0x01000032, 6, pack('V', abs($watts)));
            $response = $this->exchange($socket, self::element(0x01000030, self::CONTAINER, $request))[0x01800030] ?? null;
            if ($response === null || self::decodeEnergy($response) !== abs($watts)) {
                throw new RuntimeException('Das E3/DC-Gerät hat die Batterie-Sollleistung nicht bestätigt.');
            }
        } finally {
            fclose($socket);
        }
    }

    private const NAMED_PERIOD = 0x0140027A;
    private const PERIOD_FIELDS = [
        'name' => [0x01800302, 13],
        'type' => [0x01000083, 3],
        'days' => [0x01800303, 3],
        'active' => [0x01800301, 1],
        'start' => [0x01800304, 7],
        'end' => [0x01800305, 7]
    ];

    public function readNamedIdlePeriods(string $host, int $port, string $user, string $password): array
    {
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            return array_column($this->namedIdlePeriods($socket), 'values');
        } finally {
            fclose($socket);
        }
    }

    public function writeNamedIdlePeriod(string $host, int $port, string $user, string $password, array $period): void
    {
        $clock = static function (string $time): int {
            if (!preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time)) {
                throw new RuntimeException('Uhrzeiten im Format HH:MM eingeben.');
            }
            [$hours, $minutes] = explode(':', $time);
            return (int) $hours * 3600 + (int) $minutes * 60;
        };
        $name = trim($period['name']);
        if ($name === '' || preg_match('/[[:cntrl:]]/u', $name) !== 0 || !in_array($period['type'], [0, 1], true)
            || $period['days'] < 1 || $period['days'] > 127) {
            throw new RuntimeException('Beschreibung, Sperrart und mindestens einen Wochentag angeben.');
        }
        $wanted = ['name' => $name, 'type' => $period['type'], 'days' => $period['days'],
            'active' => (int) $period['active'], 'start' => $clock($period['start']), 'end' => $clock($period['end'])];
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            $entries = $this->namedIdlePeriods($socket);
            $matches = array_keys(array_filter($entries, static fn (array $entry): bool => $entry['values']['name'] === $name));
            if (count($matches) > 1) {
                throw new RuntimeException('Die Beschreibung ist auf diesem Gerät mehrfach vorhanden.');
            }
            $index = $matches[0] ?? count($entries);
            $fields = $entries[$index]['fields'] ?? [];
            foreach (self::PERIOD_FIELDS as $key => [$tag, $format]) {
                $value = $wanted[$key];
                $fields[$tag] = [$format, match ($format) {
                    13 => $value,
                    7 => pack('V', $value),
                    default => chr($value)
                }];
            }
            $entries[$index] = ['values' => $wanted, 'fields' => $fields];
            $this->replaceNamedIdlePeriods($socket, $entries);
        } finally {
            fclose($socket);
        }
    }

    public function deleteNamedIdlePeriod(string $host, int $port, string $user, string $password, array $selected): void
    {
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            $entries = $this->namedIdlePeriods($socket);
            $matches = array_keys(array_filter($entries, static fn (array $entry): bool => $entry['values'] === $selected));
            if (count($matches) !== 1) {
                throw new RuntimeException('Die Sperrzeit wurde geändert, entfernt oder ist mehrfach vorhanden. Liste erneut auslesen.');
            }
            unset($entries[$matches[0]]);
            $this->replaceNamedIdlePeriods($socket, $entries);
        } finally {
            fclose($socket);
        }
    }

    private function replaceNamedIdlePeriods($socket, array $entries): void
    {
        // V2 writes the complete list. Preserve the order and fields of other rules.
        $payload = '';
        foreach ($entries as $entry) {
            $payload .= self::element(self::NAMED_PERIOD, self::CONTAINER, self::encodeIdleFields($entry['fields']));
        }
        if (strlen($payload) > 65524) {
            throw new RuntimeException('Die Liste ist zu groß für eine RSCP-Nachricht.');
        }
        $response = $this->exchange($socket, self::element(0x0100002F, self::CONTAINER, $payload))[0x0180002F] ?? null;
        if (($response[0] ?? self::ERROR) === self::ERROR || $response === [1, "\x00"]) {
            throw new RuntimeException('Das E3/DC-Gerät hat die Sperrzeitenliste nicht bestätigt.');
        }
        $expected = array_column($entries, 'values');
        $actual = array_column($this->namedIdlePeriods($socket), 'values');
        sort($expected);
        sort($actual);
        if ($expected !== $actual) {
            throw new RuntimeException('Die zurückgelesene Sperrzeitenliste weicht von der Vorgabe ab.');
        }
    }

    private function namedIdlePeriods($socket, bool $allowUnsupported = false): array
    {
        $response = $this->exchange($socket, self::element(0x01000033, 0, ''))[0x01800033] ?? null;
        if ($allowUnsupported && in_array($response, [[self::ERROR, pack('V', 1)], [self::ERROR, pack('V', 7)]], true)) {
            return [];
        }
        if (($response[0] ?? null) !== self::CONTAINER) {
            throw new RuntimeException('RSCP-V2-Sperrzeiten konnten vom Gerät nicht gelesen werden.');
        }
        $entries = [];
        foreach ($response[1] as $tag => [$format, $fields]) {
            if (($tag & 0xFFFFFFFF) === 0x0180008A && $format !== self::ERROR) {
                continue;
            }
            if (($tag & 0xFFFFFFFF) !== self::NAMED_PERIOD || $format !== self::CONTAINER) {
                throw new RuntimeException('Unerwarteter Datensatz in der RSCP-V2-Sperrzeitenliste.');
            }
            $values = [];
            foreach (self::PERIOD_FIELDS as $key => [$fieldTag, $type]) {
                // Older, unnamed rules can be returned through the V2 command.
                if ($key === 'name' && !isset($fields[$fieldTag])) {
                    $values[$key] = '';
                    continue;
                }
                [$actualType, $bytes] = $fields[$fieldTag] ?? [null, ''];
                $length = is_string($bytes) ? strlen($bytes) : -1;
                $valid = match ($type) {
                    13 => $actualType === 13 && $length >= 0,
                    1 => in_array($actualType, [1, 2, 3], true) && $length === 1 && ord($bytes) <= 1,
                    3 => in_array($actualType, [2, 3], true) && $length === 1,
                    7 => in_array($actualType, [6, 7], true) && $length === 4
                };
                if (!$valid) {
                    throw new RuntimeException(sprintf(
                        'RSCP-V2-Sperrzeit %d: Feld %s (0x%08X) %s.',
                        count($entries) + 1,
                        $key,
                        $fieldTag,
                        $actualType === null ? 'fehlt' : sprintf('hat Typ %d, Länge %d', $actualType, $length)
                    ));
                }
                $values[$key] = match ($type) {
                    13 => rtrim($bytes, "\0"),
                    7 => unpack('V', $bytes)[1],
                    default => ord($bytes)
                };
            }
            $entries[] = ['values' => $values, 'fields' => $fields];
        }
        return $entries;
    }

    private static function encodeIdleFields(array $fields): string
    {
        $encoded = '';
        foreach ($fields as $tag => [$type, $value]) {
            if ($type === self::ERROR) {
                throw new RuntimeException('Die Sperrzeitenliste enthält ein fehlerhaftes Gerätefeld.');
            }
            $encoded .= self::element($tag & 0xFFFFFFFF, $type,
                $type === self::CONTAINER ? self::encodeIdleFields($value) : $value);
        }
        return $encoded;
    }

    public function writeIdlePeriod(string $host, int $port, string $user, string $password, int $type, int $day, bool $active, string $start, string $end): array
    {
        if ($type < 0 || $type > 1 || $day < 0 || $day > 6
            || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $start)
            || !preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $end)) {
            throw new RuntimeException('Sperrzeit ungültig. Uhrzeiten im Format HH:MM eingeben.');
        }
        $clock = static function (string $time): string {
            [$hour, $minute] = explode(':', $time);
            return self::element(0x01000087, 3, chr((int) $hour)) . self::element(0x01000088, 3, chr((int) $minute));
        };
        $period = self::element(0x01000083, 3, chr($type)) . self::element(0x01000084, 3, chr($day))
            . self::element(0x01000089, 1, chr((int) $active))
            . self::element(0x01000085, self::CONTAINER, $clock($start))
            . self::element(0x01000086, self::CONTAINER, $clock($end));
        $request = self::element(0x01000081, self::CONTAINER, self::element(0x01000082, self::CONTAINER, $period));
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            // V1 writes can collapse existing V2 rules to one time window per day.
            if ($this->namedIdlePeriods($socket, true) !== []) {
                throw new RuntimeException('Auf dem Gerät existieren RSCP-V2-Sperrzeiten. Änderungen in der Batterieinstanz über RSCP V2 vornehmen.');
            }
            $response = $this->exchange($socket, $request)[0x01800081] ?? null;
            if ($response === null || $response[0] === self::ERROR) {
                throw new RuntimeException('Das E3/DC-Gerät hat die Sperrzeit nicht bestätigt.');
            }
            $periods = $this->readIdlePeriodsFromSession($socket);
            if (($periods[$type . ':' . $day] ?? null) !== [$active, $start, $end]) {
                throw new RuntimeException('Die zurückgelesene Sperrzeit entspricht nicht der Vorgabe.');
            }
            return $periods;
        } finally {
            fclose($socket);
        }
    }

    public function readIdlePeriods(string $host, int $port, string $user, string $password): array
    {
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            return $this->readIdlePeriodsFromSession($socket);
        } finally {
            fclose($socket);
        }
    }

    private function readIdlePeriodsFromSession($socket): array
    {
        $readback = $this->exchange($socket, self::element(0x01000080, 0, ''))[0x01800080] ?? null;
        if (($readback[0] ?? null) !== self::CONTAINER) {
            throw new RuntimeException('Die Sperrzeiten konnten nicht zurückgelesen werden.');
        }
        $clock = static function (array $fields): ?string {
            $hour = $fields[0x01000087][1] ?? '';
            $minute = $fields[0x01000088][1] ?? '';
            if (strlen($hour) !== 1 || strlen($minute) !== 1 || ord($hour) > 23 || ord($minute) > 59) {
                return null;
            }
            return sprintf('%02d:%02d', ord($hour), ord($minute));
        };
        $periods = [];
        foreach ($readback[1] as $tag => [$format, $fields]) {
            if (($tag & 0xFFFFFFFF) !== 0x01000082 || $format !== self::CONTAINER) {
                continue;
            }
            $type = $fields[0x01000083][1] ?? '';
            $day = $fields[0x01000084][1] ?? '';
            $active = $fields[0x01000089][1] ?? '';
            $start = $clock($fields[0x01000085][1] ?? []);
            $end = $clock($fields[0x01000086][1] ?? []);
            if (strlen($type) === 1 && ord($type) <= 1 && strlen($day) === 1 && ord($day) <= 6
                && strlen($active) === 1 && ord($active) <= 1 && $start !== null && $end !== null) {
                $periods[ord($type) . ':' . ord($day)] = [ord($active) === 1, $start, $end];
            }
        }
        return $periods;
    }

    public function readBatteryIndex(string $host, int $port, string $user, string $password, int $index): array
    {
        if ($index < 0 || $index > 255) {
            throw new RuntimeException('Ungültiger Batterieindex.');
        }
        $request = self::element(0x03040001, 5, pack('v', $index));
        foreach ([0x03000043, 0x0300000D, 0x03000026, 0x0300000C] as $tag) {
            $request .= self::element($tag, 0, '');
        }
        $socket = $this->openSession($host, $port, $user, $password);
        try {
            return self::describe($this->exchange($socket, self::element(0x03040000, self::CONTAINER, $request)));
        } finally {
            fclose($socket);
        }
    }

    private function readSpecification($socket): array
    {
        $specification = [];
        $batteryError = '';
        try {
            $answer = $this->exchange($socket, self::element(0x01000097, 0, ''));
            $specification = self::decodeInstalledCapacity($answer[0x01800098] ?? []);
            $capacity = $specification['Installierte Kapazität (Wh)'] ?? null;
            if ($capacity === null) {
                $batteryError = 'EMS liefert keine installierte Batteriekapazität.';
            } elseif ($capacity < 100) {
                $batteryError = 'EMS meldet ' . $capacity . ' Wh. Der Wert ist für einen Hausspeicher unplausibel.';
                $specification = [];
            }
        } catch (RuntimeException $error) {
            $batteryError = $error->getMessage();
        }
        return ['specification' => $specification, 'batteryError' => $batteryError];
    }

    // The EMS system specification uses repeated child containers; parseElements
    // gives outer occurrences unique keys while preserving their original low 32 bits.
    private static function decodeInstalledCapacity(array $response): array
    {
        if (($response[0] ?? null) !== self::CONTAINER) {
            return [];
        }
        foreach ($response[1] as $tag => $entry) {
            if (($tag & 0xFFFFFFFF) !== 0x01000099 || $entry[0] !== self::CONTAINER) {
                continue;
            }
            $fields = $entry[1];
            $name = $fields[0x0100009B] ?? null;
            if (($name[0] ?? null) !== 0x0D || rtrim($name[1], "\0") !== 'installedBatteryCapacity') {
                continue;
            }
            $value = $fields[0x0100009C] ?? null;
            $capacity = $value === null ? null : self::decodeEnergy($value);
            if ($capacity !== null && $capacity > 0) {
                return ['Installierte Kapazität (Wh)' => $capacity];
            }
        }
        return [];
    }

    private function openSession(string $host, int $port, string $user, string $password)
    {
        $address = str_contains($host, ':') ? '[' . $host . ']' : $host;
        $socket = @stream_socket_client('tcp://' . $address . ':' . $port, $code, $message, 2.0);
        if ($socket === false) {
            throw new RuntimeException('RSCP-Gerät ist nicht erreichbar.');
        }
        try {
            stream_set_timeout($socket, 2);
            // Every TCP session starts with the RSCP initial IV in both directions.
            // Chain encrypted frames only within the current session.
            $this->sendIV = $this->receiveIV = str_repeat("\xFF", self::BLOCK_SIZE);
            $credentials = self::element(2, 0x0D, $user) . self::element(3, 0x0D, $password);
            $auth = $this->exchange($socket, self::element(self::AUTH_REQUEST, self::CONTAINER, $credentials));
            $response = $auth[self::AUTH_RESPONSE] ?? null;
            if ($response === null) {
                throw new RuntimeException('Der RSCP-Endpunkt lieferte keine Anmeldeantwort.');
            }
            if ($response[0] === self::ERROR) {
                $errorCode = strlen($response[1]) === 4 ? unpack('V', $response[1])[1] : null;
                throw new RuntimeException($errorCode === 2 ? 'RSCP-Anmeldung abgewiesen (Zugriff verweigert).'
                    : 'RSCP-Anmeldung fehlgeschlagen' . ($errorCode === null ? '.' : ' (Fehlercode ' . $errorCode . ').'));
            }
            $accessLevel = self::decodeEnergy($response);
            if ($accessLevel === 0) {
                throw new RuntimeException('RSCP-Anmeldung abgewiesen (Benutzerebene 0).');
            }
            if ($accessLevel === null || $accessLevel < 0) {
                throw new RuntimeException('RSCP-Endpunkt lieferte eine ungültige Benutzerebene.');
            }

            return $socket;
        } catch (RuntimeException $error) {
            fclose($socket);
            throw $error;
        }
    }

    private static function decodeEnergy(array $element): int|float|null
    {
        [$type, $data] = $element;
        $format = [0x02 => 'c', 0x03 => 'C', 0x04 => 'v', 0x05 => 'v', 0x06 => 'V', 0x07 => 'V', 0x08 => 'P', 0x09 => 'P', 0x0A => 'g', 0x0B => 'e'][$type] ?? null;
        $length = [0x02 => 1, 0x03 => 1, 0x04 => 2, 0x05 => 2, 0x06 => 4, 0x07 => 4, 0x08 => 8, 0x09 => 8, 0x0A => 4, 0x0B => 8][$type] ?? null;
        if ($format === null || strlen($data) !== $length) {
            return null;
        }
        $value = unpack($format, $data)[1];
        if ($type === 0x04 && $value >= 0x8000) {
            $value -= 0x10000;
        }
        if ($type === 0x06 && $value >= 0x80000000) {
            $value -= 0x100000000;
        }
        return is_finite((float) $value) ? $value : null;
    }

    private static function element(int $tag, int $type, string $value): string
    {
        return pack('VCv', $tag, $type, strlen($value)) . $value;
    }

    private function exchange($socket, string $request): array
    {
        $frame = "\xE3\xDC\x00\x11" . pack('PVv', time(), 0, strlen($request)) . $request;
        $frame .= pack('V', crc32($frame));
        $frame = str_pad($frame, (int) (ceil(strlen($frame) / self::BLOCK_SIZE) * self::BLOCK_SIZE), "\0");
        $this->cipher->setIV($this->sendIV);
        $encrypted = $this->cipher->encrypt($frame);
        $this->sendIV = substr($encrypted, -self::BLOCK_SIZE);
        for ($sent = 0, $length = strlen($encrypted); $sent < $length; $sent += $written) {
            $written = @fwrite($socket, substr($encrypted, $sent));
            if (!$written) {
                throw new RuntimeException('RSCP-Anfrage konnte nicht gesendet werden.');
            }
        }

        $encrypted = $this->readBytes($socket, self::BLOCK_SIZE);
        $this->cipher->setIV($this->receiveIV);
        $header = $this->cipher->decrypt($encrypted);
        if (substr($header, 0, 2) !== "\xE3\xDC") {
            throw new RuntimeException('RSCP-Antwort konnte nicht entschlüsselt werden.');
        }
        $payloadLength = unpack('v', substr($header, 16, 2))[1];
        $crcPresent = (ord($header[3]) & 0x10) !== 0;
        $dataLength = self::HEADER_SIZE + $payloadLength;
        $length = (int) (ceil(($dataLength + ($crcPresent ? 4 : 0)) / self::BLOCK_SIZE) * self::BLOCK_SIZE);
        if ($length > self::BLOCK_SIZE) {
            $encrypted .= $this->readBytes($socket, $length - self::BLOCK_SIZE);
        }
        $this->cipher->setIV($this->receiveIV);
        $frame = $this->cipher->decrypt($encrypted);
        $this->receiveIV = substr($encrypted, -self::BLOCK_SIZE);

        if ($crcPresent && pack('V', crc32(substr($frame, 0, $dataLength))) !== substr($frame, $dataLength, 4)) {
            throw new RuntimeException('Prüfsumme der RSCP-Antwort ist ungültig.');
        }
        return self::parseElements(substr($frame, self::HEADER_SIZE, $payloadLength));
    }

    private function readBytes($socket, int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $part = @fread($socket, $length - strlen($bytes));
            if ($part === false || $part === '') {
                throw new RuntimeException('RSCP-Verbindung geschlossen oder Zeitlimit erreicht.');
            }
            $bytes .= $part;
        }
        return $bytes;
    }

    private static function parseElements(string $data, int $depth = 0): array
    {
        if ($depth > 8) {
            throw new RuntimeException('RSCP-Antwort ist zu tief verschachtelt.');
        }
        $values = [];
        $size = strlen($data);
        for ($offset = 0; $offset < $size; $offset += 7 + $length) {
            if ($size - $offset < 7) {
                throw new RuntimeException('RSCP-Datenelement ist unvollständig.');
            }
            ['tag' => $tag, 'type' => $type, 'length' => $length] = unpack('Vtag/Ctype/vlength', substr($data, $offset, 7));
            if ($length > $size - $offset - 7) {
                throw new RuntimeException('RSCP-Datenelement ist unvollständig.');
            }
            $value = substr($data, $offset + 7, $length);
            while (isset($values[$tag])) {
                $tag += 0x100000000;
            }
            $values[$tag] = [$type, $type === self::CONTAINER ? self::parseElements($value, $depth + 1) : $value];
        }
        return $values;
    }
}
