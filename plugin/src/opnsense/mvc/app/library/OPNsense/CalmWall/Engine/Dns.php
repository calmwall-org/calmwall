<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * The router's global DNS. Pure. Each mode is tested with a real lookup before it is chosen;
 * forwarders that are not CalmWall's (e.g. home.arpa -> 127.0.0.1:53053) are never touched.
 */
final class Dns
{
    public const PROVIDERS = [
        'cloudflare' => ['name' => 'Cloudflare', 'verify' => 'cloudflare-dns.com', 'servers' => ['1.1.1.1', '1.0.0.1']],
        'quad9' => ['name' => 'Quad9', 'verify' => 'dns.quad9.net', 'servers' => ['9.9.9.9', '149.112.112.112']],
    ];
    public const MODES = ['dot', 'plain', 'recursive'];
    /** the order "Find a DNS that works" and the wizard test in */
    public const ORDER = self::MODES;
    /** unbound.dots.dot fields compared for "changed" and "drift" */
    public const DOT_FIELDS = ['enabled', 'type', 'domain', 'server', 'port', 'verify', 'forward_tcp_upstream',
        'forward_first', 'description'];

    public static function mode(array $settings): string
    {
        $m = (string)($settings['dns_upstream'] ?? 'recursive');
        return in_array($m, self::MODES, true) ? $m : 'recursive';
    }

    /** the chosen providers (dot and plain modes) */
    public static function providers(array $settings): array
    {
        if (self::mode($settings) === 'recursive') {
            return [];
        }
        return array_values(array_filter(['cloudflare', 'quad9'], fn($p) => !empty($settings["dot_$p"])));
    }

    /** the servers a forwarding mode asks: [[address, TLS name], ...]; both providers when none is chosen */
    public static function servers(array $settings): array
    {
        $chosen = array_values(array_filter(['cloudflare', 'quad9'], fn($p) => !empty($settings["dot_$p"])));
        $out = [];
        foreach ($chosen !== [] ? $chosen : array_keys(self::PROVIDERS) as $p) {
            foreach (self::PROVIDERS[$p]['servers'] as $server) {
                $out[] = [$server, self::PROVIDERS[$p]['verify']];
            }
        }
        return $out;
    }

    /**
     * @return array ['dots' => [key => ['network' => null, 'about' => [], 'step', 'fields']],
     *                'dnssec' => '1'|'0']
     */
    public static function desired(array $settings): array
    {
        $dots = [];
        $tls = self::mode($settings) === 'dot';
        foreach (self::providers($settings) as $p) {
            $name = self::PROVIDERS[$p]['name'];
            foreach (self::PROVIDERS[$p]['servers'] as $i => $server) {
                // the key stays "dot:" in both modes: a switch changes the entries, never recreates them
                $dots["dot:$p:$i"] = ['network' => null, 'about' => [],
                    'step' => $tls ? Text::t('send DNS questions encrypted to %s (%s)', $name, $server)
                        : Text::t('send DNS questions to %s (%s), not encrypted', $name, $server),
                    'fields' => ['enabled' => '1', 'type' => $tls ? 'dot' : 'forward', 'domain' => '', 'server' => $server,
                        'port' => $tls ? '853' : '53', 'verify' => $tls ? self::PROVIDERS[$p]['verify'] : '',
                        'forward_tcp_upstream' => '0', 'forward_first' => '0',
                        'description' => Names::MARKER . ($tls ? ' DNS over TLS: ' : ' DNS: ') . $name]];
            }
        }
        return ['dots' => $dots, 'dnssec' => !empty($settings['dnssec']) ? '1' : '0'];
    }

    /** "Recursive" / "Encrypted via Cloudflare and Quad9" / "Cloudflare and Quad9, not encrypted" */
    public static function upstreamText(array $settings): string
    {
        $names = array_map(fn($p) => self::PROVIDERS[$p]['name'], self::providers($settings));
        if ($names === []) {
            return Text::t('Recursive');
        }
        $both = count($names) === 2;
        if (self::mode($settings) === 'plain') {
            return $both ? Text::t('%s and %s, not encrypted', $names[0], $names[1]) : Text::t('%s, not encrypted', $names[0]);
        }
        return $both ? Text::t('Encrypted via %s and %s', $names[0], $names[1]) : Text::t('Encrypted via %s', $names[0]);
    }

    /** "Encrypted DNS (Cloudflare and Quad9)" / "Router's own DNS (recursive)": the DNS page's title of the choice */
    public static function modeTitle(array $settings, bool $forwarding): string
    {
        $names = array_map(fn($p) => self::PROVIDERS[$p]['name'], self::providers($settings));
        if ($names !== []) {
            $both = count($names) === 2;
            if (self::mode($settings) === 'plain') {
                return $both ? Text::t('DNS via %s and %s (not encrypted)', $names[0], $names[1]) : Text::t('DNS via %s (not encrypted)', $names[0]);
            }
            return $both ? Text::t('Encrypted DNS (%s and %s)', $names[0], $names[1]) : Text::t('Encrypted DNS (%s)', $names[0]);
        }
        return $forwarding ? Text::t('Router\'s DNS (forwarding, set in OPNsense)') : Text::t('Router\'s own DNS (recursive)');
    }

    /** pre-flight: a forwarding mode needs at least one provider */
    public static function check(array $settings): ?string
    {
        if (self::mode($settings) !== 'recursive' && self::providers($settings) === []) {
            return Text::t('Choose Cloudflare, Quad9 or both.');
        }
        return null;
    }

    /** the first mode of ORDER that worked ($works: mode => bool), or null */
    public static function choose(array $works): ?string
    {
        foreach (self::ORDER as $m) {
            if (!empty($works[$m])) {
                return $m;
            }
        }
        return null;
    }

    /**
     * A person's own choice changes only on their explicit move to encryption ($onlyDot); an
     * automatic one only when the DNS in use does not answer.
     * @param ?bool $current the DNS in use answered (null: not asked)
     * @param ?string $found the first mode that worked in the test, or null
     * @return array ['save' => mode|null, 'choice' => auto|person, 'ok' => bool, 'line']
     */
    public static function findDecision(array $settings, bool $onlyDot, ?bool $current, ?string $found): array
    {
        $choice = ($settings['dns_choice'] ?? 'auto') === 'person' ? 'person' : 'auto';
        $saved = self::mode($settings);
        $out = fn(?string $save, bool $ok, string $line) => ['save' => $save, 'choice' => $choice, 'ok' => $ok, 'line' => $line];
        if ($onlyDot) {
            if ($found !== 'dot') {
                return $out(null, false, $saved === 'plain' ? self::stillBlockedLine($settings) : self::refusedLine('dot', $settings));
            }
            return $out($saved === 'dot' ? null : 'dot', true, self::chosenLine('dot', $settings));
        }
        if ($current === true) {
            return $out(null, true, $choice === 'person' ? Text::t('Website names work with your choice.') : Text::t('Website names work now.'));
        }
        if ($found === null) {
            return $out(null, false, self::chosenLine(null, $settings));
        }
        if ($choice === 'person') {
            return $out(null, true, Text::t('%s works in your network. Your own choice stays; you can change it on the DNS page.', self::modeName($found, $settings)));
        }
        if ($found === $saved) {
            // the same settings answer in the test but not in the running Unbound: the fix is there
            return $out(null, false, Text::t('Your DNS choice works in a test, but Unbound DNS on this router does not answer. Restart Unbound DNS in OPNsense: Services, Unbound DNS.'));
        }
        return $out($found, true, self::chosenLine($found, $settings));
    }

    /** "Encrypted DNS via Quad9" / "DNS via Quad9 without encryption" / "The router's own DNS (recursive)" */
    private static function modeName(string $mode, array $settings): string
    {
        $who = self::providerText($settings);
        return match ($mode) {
            'dot' => Text::t('Encrypted DNS via %s', $who),
            'plain' => Text::t('DNS via %s without encryption', $who),
            default => Text::t('The router\'s own DNS (recursive)'),
        };
    }

    /** "Cloudflare and Quad9" / "Quad9": the providers a forwarding mode asks (both when none is chosen) */
    public static function providerText(array $settings): string
    {
        $chosen = array_values(array_filter(['cloudflare', 'quad9'], fn($p) => !empty($settings["dot_$p"])));
        $names = array_map(fn($p) => self::PROVIDERS[$p]['name'], $chosen !== [] ? $chosen : array_keys(self::PROVIDERS));
        return count($names) === 2 ? Text::t('%s and %s', $names[0], $names[1]) : $names[0];
    }

    /** one sentence: what was chosen and why (null: nothing works, nothing is changed) */
    public static function chosenLine(?string $mode, array $settings): string
    {
        $who = self::providerText($settings);
        return match ($mode) {
            'dot' => Text::t('Encrypted DNS via %s works in your network.', $who),
            'plain' => Text::t('Your network blocks encrypted DNS; CalmWall uses %s without encryption.', $who),
            'recursive' => Text::t('Your network blocks DNS to %s; CalmWall asks the internet\'s root servers directly.', $who),
            default => Text::t('No DNS choice can look up website names right now, so nothing was changed. Check that the internet connection works (cables, the provider\'s router), then try again.'),
        };
    }

    /** the wizard's warning above "What will be done" when no DNS works (nothing has been applied yet) */
    public static function noneBeforeApply(): string
    {
        return Text::t('No DNS choice can look up website names right now. CalmWall leaves DNS as it is; check that the internet connection works (cables, the provider\'s router). After the setup, Health offers "Find a DNS that works".');
    }

    /** "Try encrypted again" while port 853 is still blocked */
    public static function stillBlockedLine(array $settings): string
    {
        return Text::t('Encrypted DNS is still blocked in your network. CalmWall keeps using %s without encryption.', self::providerText($settings));
    }

    /** why a chosen mode is refused on the DNS page (its real lookup test failed) */
    public static function refusedLine(string $mode, array $settings): string
    {
        return match ($mode) {
            'dot' => Text::t('Encrypted DNS does not work in your network (port 853 is blocked), so nothing was changed.'),
            'plain' => Text::t('DNS to %s does not work in your network, so nothing was changed.', self::providerText($settings)),
            default => Text::t('The root servers cannot be reached from your network (it blocks or changes DNS), so nothing was changed.'),
        };
    }
}
