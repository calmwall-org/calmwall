<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */


namespace OPNsense\CalmWall\Engine;

/**
 * Access levels and built-in network templates.
 * A template = name + icon + access level + defaults for the security toggles.
 */
final class Templates
{
    public const LEVELS = ['trusted', 'isolated', 'offline'];

    /** security toggles of a network, in the order of the UI */
    public const TOGGLES = [
        'block_to_other', 'block_from_other', 'block_from_trusted', 'block_admin',
        'block_ping', 'scan_protection', 'force_dns',
    ];

    private const BUILTIN = [
        // id => [name, description, icon, level, toggles (TOGGLES order), flags]
        'trusted' => ['Trusted', 'Your computers and phones', 'trusted', 'trusted', [0, 1, 0, 0, 0, 0, 0], []],
        'guests' => ['Guests', 'Internet only, fully isolated', 'guests', 'isolated', [1, 1, 1, 1, 1, 1, 1], []],
        'iot' => ['Smart home (IoT)', 'Internet, isolated from your devices', 'iot', 'isolated', [1, 1, 0, 1, 0, 1, 1], []],
        'media' => ['TV / Media', 'Internet for TVs and streaming boxes', 'media', 'isolated', [1, 1, 0, 1, 0, 1, 1],
            ['hint' => 'Casting from another network (AirPlay, Chromecast) does not work yet. If you need it, put the TV in a Trusted network.']],
        'cameras' => ['Cameras', 'No internet', 'cameras', 'offline', [1, 1, 0, 1, 1, 1, 1], []],
        'kids' => ['Kids', 'Internet with a content filter', 'kids', 'isolated', [1, 1, 0, 1, 0, 1, 1], []],
        // hidden: kept so networks created as "Custom" keep their name
        'custom' => ['Custom', 'For advanced users', 'custom', 'isolated', [1, 1, 0, 1, 0, 1, 1], ['custom' => true, 'hidden' => true]],
    ];

    /** default network name per template (ASCII display names) */
    private const NETWORK_NAME = ['trusted' => 'Trusted', 'guests' => 'Guests', 'iot' => 'Smart home',
        'media' => 'TV / Media', 'cameras' => 'Cameras', 'kids' => 'Kids', 'custom' => 'Network'];

    public static function exists(string $id): bool
    {
        return isset(self::BUILTIN[$id]);
    }

    /** @return array list of templates for the API (translated) */
    public static function all(bool $includeHidden = false): array
    {
        $out = [];
        foreach (self::BUILTIN as $id => [$name, $descr, $icon, $level, $toggles, $flags]) {
            if (!empty($flags['hidden']) && !$includeHidden) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => Text::t($name),
                'description' => Text::t($descr),
                'icon' => $icon,
                'access_level' => $level,
                'level_name' => self::levelName($level),
                'toggles' => array_combine(self::TOGGLES, array_map('boolval', $toggles)),
                'dns_filter' => Filters::templateDefault($id),
                // Kids starts with its own DNS filter settings
                'dns_own' => in_array($id, Filters::OWN_TEMPLATES, true),
                'custom' => !empty($flags['custom']),
                'hidden' => !empty($flags['hidden']),
                'hint' => isset($flags['hint']) ? Text::t($flags['hint']) : '',
                // prefilled network name on New network; a valid display name
                'network_name' => Text::t(self::NETWORK_NAME[$id] ?? 'Network'),
            ];
        }
        return $out;
    }

    /** model field values a template sets on a network */
    public static function defaults(string $id): array
    {
        [, , , $level, $toggles] = self::BUILTIN[$id] ?? self::BUILTIN['custom'];
        $out = ['template' => self::exists($id) ? $id : 'custom', 'access_level' => $level,
            'dns_filter' => Filters::templateDefault($id), 'dns_own' => in_array($id, Filters::OWN_TEMPLATES, true)];
        foreach (self::TOGGLES as $i => $toggle) {
            $out[$toggle] = (bool)$toggles[$i];
        }
        return $out;
    }

    /** the name a new network of this type gets ("Smart home", "Guests") */
    public static function networkName(string $id): string
    {
        return Text::t(self::NETWORK_NAME[$id] ?? 'Network');
    }

    public static function name(string $id): string
    {
        return isset(self::BUILTIN[$id]) ? Text::t(self::BUILTIN[$id][0]) : $id;
    }

    public static function levelName(string $level): string
    {
        return match ($level) {
            'trusted' => Text::t('Trusted'),
            'isolated' => Text::t('Isolated'),
            'offline' => Text::t('Offline'),
            default => $level,
        };
    }

    /**
     * True when level or toggles differ from the defaults of the network's template
     * (shown as "Guests (changed)"). Networks from the "Custom" template never count as changed.
     */
    public static function isChanged(array $net): bool
    {
        $template = (string)($net['template'] ?? '');
        if (!self::exists($template) || $template === 'custom') {
            return false;
        }
        foreach (self::defaults($template) as $field => $value) {
            if ($field === 'template') {
                continue;
            }
            $actual = $net[$field] ?? null;
            if (is_bool($value) ? (bool)$actual !== $value : (string)$actual !== (string)$value) {
                return true;
            }
        }
        return false;
    }

    /**
     * What a network is compared with: its type, or for a "Custom" or an unknown type, what its
     * access level promises. The access map, Health and the Overview all use this one reference.
     */
    public static function reference(array $net): array
    {
        $template = (string)($net['template'] ?? '');
        if (self::exists($template) && $template !== 'custom') {
            return self::defaults($template);
        }
        $level = (string)($net['access_level'] ?? 'isolated');
        return array_merge(array_fill_keys(self::TOGGLES, false), self::LEVEL_PROMISES[$level] ?? self::LEVEL_PROMISES['isolated'],
            ['access_level' => $level]);
    }

    /**
     * Where a network is more open than its reference: "access_level" when its level is (Cameras set
     * to Isolated has internet), and each toggle that is off although the reference has it on.
     * @return string[]
     */
    public static function lessSafe(array $net): array
    {
        $ref = self::reference($net);
        $open = ['offline' => 0, 'isolated' => 1, 'trusted' => 2];
        $level = (string)($net['access_level'] ?? 'isolated');
        $out = ($open[$level] ?? 1) > ($open[$ref['access_level']] ?? 1) ? ['access_level'] : [];
        foreach (self::TOGGLES as $field) {
            if (!empty($ref[$field]) && empty($net[$field]) && !($field === 'block_from_trusted' && $level === 'trusted')) {
                $out[] = $field;
            }
        }
        return $out;
    }

    /** a toggle that breaks the chosen level's promise is a "change": the level card names each one */
    public const LEVEL_PROMISES = [
        'trusted' => ['block_to_other' => false, 'block_from_other' => true, 'block_admin' => false],
        'isolated' => ['block_to_other' => true, 'block_from_other' => true, 'block_admin' => true],
        'offline' => ['block_to_other' => true, 'block_from_other' => true, 'block_admin' => true],
    ];

    /** @return string[] "can reach other networks", ... (empty: the toggles keep the level's promises) */
    public static function levelChanges(array $net): array
    {
        $out = [];
        foreach (self::LEVEL_PROMISES[(string)($net['access_level'] ?? 'isolated')] ?? [] as $toggle => $expected) {
            $on = !empty($net[$toggle]);
            if ($on === $expected) {
                continue;
            }
            $out[] = match ($toggle) {
                'block_to_other' => $on ? Text::t('cannot reach other networks') : Text::t('can reach other networks'),
                'block_from_other' => $on ? Text::t('not reachable from other networks') : Text::t('reachable from all networks'),
                'block_admin' => $on ? Text::t('cannot open the router admin page') : Text::t('can open the router admin page'),
            };
        }
        return $out;
    }

    /** "Isolated — changed: can reach other networks", one per change */
    public static function levelChangeLines(array $net): array
    {
        $level = self::levelName((string)($net['access_level'] ?? 'isolated'));
        return array_map(fn($c) => Text::t('%s — changed: %s', $level, $c), self::levelChanges($net));
    }

    /**
     * One plain line "what this network can do", for cards (Overview, Networks, phone app).
     * Always from the network's actual level and toggles, never from its template.
     */
    public static function summary(array $net): string
    {
        $level = (string)($net['access_level'] ?? 'isolated');
        $toOther = empty($net['block_to_other']);
        $fromTrusted = empty($net['block_from_trusted']);
        $fromOther = empty($net['block_from_other']);
        if ($level !== 'trusted' && $fromOther) {
            if ($level === 'offline') {
                return Text::t('No internet; reachable from all networks');
            }
            return $toOther
                ? Text::t('Internet and all networks; reachable from all networks')
                : Text::t('Internet only; reachable from all networks');
        }
        if ($level === 'offline') {
            return $fromTrusted
                ? Text::t('No internet; reachable only from Trusted networks')
                : Text::t('No internet, fully isolated');
        }
        if ($toOther) {
            return Text::t('Internet and all networks');
        }
        if ($level === 'trusted') {
            return Text::t('Internet only');
        }
        return $fromTrusted ? Text::t('Internet only, isolated') : Text::t('Internet only, fully isolated');
    }

    /**
     * A changed type and what the network can do afterwards, first in "What will be done".
     * Empty for a new network or when neither changes.
     */
    public static function typeSteps(array $saved, array $net): array
    {
        if ($saved === []) {
            return [];
        }
        $steps = [];
        $from = (string)($saved['template'] ?? '');
        $to = (string)($net['template'] ?? '');
        if ($from !== $to) {
            $steps[] = Text::t('Type: %s → %s', self::name($from), self::name($to));
        }
        $before = self::summary($saved);
        $after = self::summary($net);
        if ($before !== $after) {
            $steps[] = Text::t('Access: %s → %s', $before, $after);
        }
        return $steps;
    }

    /**
     * Profile of model 0.1.0 -> template, level and toggles of model 0.2.0 (used by the migration).
     */
    public static function fromProfile(string $profile): array
    {
        $map = ['trusted' => 'trusted', 'standard' => 'iot', 'guest' => 'guests', 'cameras' => 'cameras',
            'custom' => 'custom'];
        return self::defaults($map[$profile] ?? 'iot');
    }
}
