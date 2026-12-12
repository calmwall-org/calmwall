<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * Service presets of the Firewall page exceptions. Several ports
 * become a port alias (calmwall_port_<id>): MVC rules accept one port, a range or an alias.
 */
final class Services
{
    /** id => [protocol (Filter model value), ports] */
    public const PRESETS = [
        'web' => ['TCP', ['80', '443']],
        'printing' => ['TCP', ['631', '9100']],
        'rtsp' => ['TCP/UDP', ['554']],
        'smb' => ['TCP', ['445']],
        'homeassistant' => ['TCP', ['8123']],
        'ssh' => ['TCP', ['22']],
        'all' => ['any', []],
    ];

    public static function name(string $id): string
    {
        return match ($id) {
            'web' => Text::t('Web (80, 443)'),
            'printing' => Text::t('Printing (631, 9100)'),
            'rtsp' => Text::t('Video from cameras (RTSP 554)'),
            'smb' => Text::t('File sharing (SMB 445)'),
            'homeassistant' => Text::t('Home Assistant (8123)'),
            'ssh' => Text::t('SSH (22)'),
            'all' => Text::t('Everything'),
            default => Text::t('Custom'),
        };
    }

    /** short words for the access map ("Web only") */
    public static function shortName(string $id, array $e = []): string
    {
        return match ($id) {
            'web' => Text::t('Web'),
            'printing' => Text::t('Printing'),
            'rtsp' => Text::t('Video (RTSP)'),
            'smb' => Text::t('File sharing'),
            'homeassistant' => Text::t('Home Assistant'),
            'ssh' => Text::t('SSH'),
            'all' => Text::t('Everything'),
            default => Text::t('Port %s', (string)($e['ports'] ?? '')),
        };
    }

    /**
     * Protocol, destination port and the port alias (or null) of an exception.
     * @return array{0:string,1:string,2:?array} [protocol, destination_port, alias [key, fields]]
     */
    public static function ruleParts(array $e): array
    {
        $id = (string)$e['service'];
        if ($id === 'custom') {
            $proto = ['tcp' => 'TCP', 'udp' => 'UDP', 'tcp_udp' => 'TCP/UDP'][$e['protocol'] ?? 'tcp'] ?? 'TCP';
            return [$proto, (string)$e['ports'], null];
        }
        [$proto, $ports] = self::PRESETS[$id] ?? ['any', []];
        if (count($ports) > 1) {
            $name = 'calmwall_port_' . $id;
            return [$proto, $name, ["alias:port:$id", ['enabled' => '1', 'name' => $name, 'type' => 'port',
                'content' => implode("\n", $ports), 'expire' => '',
                'description' => Names::MARKER . ' ports: ' . $id]]];
        }
        return [$proto, $ports[0] ?? '', null];
    }

    /** custom port: one port or a range a-b inside 1-65535, a <= b */
    public static function validPorts(string $ports): bool
    {
        if (!preg_match('/^(\d{1,5})(?:-(\d{1,5}))?$/', $ports, $m)) {
            return false;
        }
        $a = (int)$m[1];
        $b = isset($m[2]) ? (int)$m[2] : $a;
        return $a >= 1 && $b <= 65535 && $a <= $b;
    }

    /**
     * Plain-language problems of an exception (field => message), [] when it is fine.
     * $networks: uuid => network; $lanNet: [address, bits, router address] of the untagged LAN or null.
     */
    public static function validate(array $e, array $networks, ?array $lanNet): array
    {
        $errors = [];
        $subnet = function (string $ref) use ($networks, $lanNet): ?array {
            if ($ref === 'lan') {
                return $lanNet;
            }
            return isset($networks[$ref]) ? Ip4::parseCidr((string)$networks[$ref]['subnet']) : null;
        };
        foreach (['from', 'to'] as $side) {
            $ref = (string)($e["{$side}_network"] ?? '');
            $net = $subnet($ref);
            if ($ref === '' || ($ref !== 'lan' && !isset($networks[$ref])) || ($ref === 'lan' && $lanNet === null)) {
                $errors["{$side}_network"] = Text::t('Choose a network.');
                continue;
            }
            $device = (string)($e["{$side}_device"] ?? '');
            if ($device !== '' && (!Ip4::isAddress($device) || $net === null || !Ip4::contains($net[0], $net[1], $device))) {
                $errors["{$side}_device"] = Text::t('This device is not in the chosen network.');
            } elseif ($device !== '' && $device === ($ref === 'lan' ? (string)($lanNet[2] ?? '') : (string)($networks[$ref]['gateway'] ?? ''))) {
                $errors["{$side}_device"] = Text::t('This is the router itself. An exception never opens the router.');
            }
        }
        if (empty($errors) && $e['from_network'] === $e['to_network']) {
            $errors['to_network'] = Text::t('Devices inside one network talk directly; the router cannot block that, so no exception is needed.');
        }
        $service = (string)($e['service'] ?? '');
        if ($service !== 'custom' && !isset(self::PRESETS[$service])) {
            $errors['service'] = Text::t('Choose what to allow.');
        } elseif ($service === 'custom' && !self::validPorts((string)($e['ports'] ?? ''))) {
            $errors['ports'] = Text::t('Enter one port (8080) or a range (8000-8100).');
        }
        return $errors;
    }
}
