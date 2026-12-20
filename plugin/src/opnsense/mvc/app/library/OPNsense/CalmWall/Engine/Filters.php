<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Engine;

/**
 * DNS filter levels per network on Unbound's own blocklists: one policy per distinct list set,
 * so shared lists sit in memory once; pure
 */
final class Filters
{
    /** weakest first */
    public const LEVELS = ['off', 'malware', 'light', 'balanced', 'strict'];
    /** OPNsense's built-in list keys (core/blocklists.conf) */
    public const LISTS = [
        'off' => [],
        'malware' => ['hgz013'],                   // HaGeZi Threat Intelligence mini
        'light' => ['hgz001', 'hgz013'],           // multi Light + TIF mini
        'balanced' => ['hgz003', 'hgz012', 'hgz014'], // Pro + TIF medium + bypass (TIF full alone is ~1.5 M names)
        'strict' => ['hgz005', 'hgz011', 'hgz014'],   // Pro++ + TIF full + bypass
    ];
    /** Strict also blocks the native trackers (official HaGeZi sources, as extra URLs) */
    public const STRICT_URLS = [
        'https://raw.githubusercontent.com/hagezi/dns-blocklists/main/wildcard/native.apple-onlydomains.txt',
        'https://raw.githubusercontent.com/hagezi/dns-blocklists/main/wildcard/native.winoffice-onlydomains.txt',
    ];
    /** Force DNS also needs the DoH bypass list (DoH by name) */
    public const FORCE_DNS = ['hgz014'];
    /** Kids: adult content (OISD NSFW) + HaGeZi "Safesearch not supported" */
    public const KIDS = ['oisd2', 'hgz015'];
    /** measured on OPNsense 26.7.9_3: level => [names, extra Unbound MB]; the memory hint and the RAM guard use the MB */
    public const MEASURED = [
        'malware' => [189692, 145],
        'light' => [262064, 203],
        'balanced' => [542903, 414],    // TIF medium; TIF full would be 1 690 395 / 1167 MB
        'strict' => [1713788, 1188],
    ];
    /** what the Kids lists add on top of the network's level: [entries, extra MB] (measured like MEASURED) */
    public const KIDS_MEASURED = [487353, 319]; // Kids on Balanced 1 030 256 / +733 MB, minus Balanced
    /**
     * a second policy with the same lists but another allowlist holds the names again: measured
     * +283 MB for a second Balanced next to the first (+414 MB), so about 0.68 of the level
     */
    public const COPY_SHARE = 0.68;
    /** a level may use at most this share of the router's memory (RAM guard) */
    public const RAM_SHARE = 0.4;

    /** null = fits; else the plain reason */
    public static function ramProblem(string $level, int $ramMb, bool $kids = false): ?string
    {
        $extra = (self::MEASURED[$level][1] ?? 0) + ($kids && $level !== 'off' ? self::KIDS_MEASURED[1] : 0);
        if ($ramMb <= 0 || $extra <= self::RAM_SHARE * $ramMb) {
            return null;
        }
        return Text::t('"%s" needs about %s of memory for its lists; this router has %s in total. Choose a lower level.',
            self::levelName($level), self::size($extra), self::size($ramMb));
    }

    public static function size(int $mb): string
    {
        return $mb >= 1024 ? Text::t('%s GB', number_format($mb / 1024, 1)) : Text::t('%d MB', $mb);
    }

    /** the choices for the UI: name, line, "about N names" (FilterSizes), memory, and whether it fits this router */
    public static function choices(int $ramMb): array
    {
        $out = [];
        foreach (self::LEVELS as $level) {
            $mb = self::MEASURED[$level][1] ?? 0;
            $out[] = ['id' => $level, 'name' => self::levelName($level), 'line' => self::levelLine($level),
                'about' => self::roughly(FilterSizes::LEVELS[$level] ?? 0), 'memory' => $mb > 0 ? self::size($mb) : '', 'problem' => self::ramProblem($level, $ramMb),
                // a Kids network also loads the Kids lists
                'problem_kids' => self::ramProblem($level, $ramMb, true)];
        }
        return $out;
    }

    /** three significant digits: the website's count is a week old and counts a little differently */
    public static function roughly(int $n): int
    {
        return $n < 1000 ? $n : (int)round($n, 2 - (int)floor(log10($n)));
    }

    /** what a filter policy is built from: lists and own domains, sorted (the count shows only while they match) */
    public static function builtFrom(array $fields): string
    {
        $part = function (string $v): string {
            $p = array_filter(array_map('trim', preg_split('/[,\n]/', $v)), fn($x) => $x !== '');
            sort($p);
            return implode(',', $p);
        };
        return implode('|', array_map(fn($f) => $part((string)($fields[$f] ?? '')), ['type', 'lists', 'allowlists', 'wildcards']));
    }

    /** Kids: what its extra lists add, for the form ("plus about 0.5 M entries, 300 MB") */
    public static function kidsExtra(): array
    {
        return ['entries' => self::KIDS_MEASURED[0], 'memory' => self::KIDS_MEASURED[1] > 0 ? self::size(self::KIDS_MEASURED[1]) : ''];
    }

    private const HAGEZI = 'https://github.com/hagezi/dns-blocklists';
    /** list key or extra URL -> [plain name, what it blocks, project page] ("What is in this level") */
    private const LIST_INFO = [
        'hgz013' => ['HaGeZi Threat Intelligence (mini)', 'malware, phishing, scams', self::HAGEZI],
        'hgz012' => ['HaGeZi Threat Intelligence (medium)', 'malware, phishing, scams', self::HAGEZI],
        'hgz011' => ['HaGeZi Threat Intelligence (full)', 'malware, phishing, scams', self::HAGEZI],
        'hgz001' => ['HaGeZi Light', 'the worst ads and trackers', self::HAGEZI],
        'hgz003' => ['HaGeZi Pro', 'ads, trackers, malware', self::HAGEZI],
        'hgz005' => ['HaGeZi Pro++', 'more ads and trackers; some sites may break', self::HAGEZI],
        'hgz014' => ['HaGeZi DoH/VPN/TOR/Proxy bypass', 'stops devices from going around the filter with encrypted DNS', self::HAGEZI],
        'hgz015' => ['HaGeZi Safesearch not supported', 'search engines that cannot be forced to SafeSearch', self::HAGEZI],
        'oisd2' => ['oisd NSFW', 'adult sites', 'https://oisd.nl'],
        self::STRICT_URLS[0] => ['HaGeZi native tracker: Apple', 'tracking built into Apple devices', self::HAGEZI],
        self::STRICT_URLS[1] => ['HaGeZi native tracker: Windows/Office', 'tracking built into Windows and Office', self::HAGEZI],
    ];

    /** one line of "What is in this level" */
    public static function listLine(string $key): array
    {
        [$name, $what, $url] = self::LIST_INFO[$key] ?? [$key, '', ''];
        return ['name' => $name, 'what' => Text::t($what), 'url' => $url];
    }

    /** the lines per level, and what Kids and Force DNS add (for the UI) */
    public static function listInfo(): array
    {
        $levels = [];
        foreach (self::LEVELS as $level) {
            $levels[$level] = array_map([self::class, 'listLine'],
                array_merge(self::LISTS[$level], $level === 'strict' ? self::STRICT_URLS : []));
        }
        return ['levels' => $levels, 'kids' => array_map([self::class, 'listLine'], self::KIDS),
            'force_dns' => array_map([self::class, 'listLine'], self::FORCE_DNS),
            'note' => Text::t('Free lists, downloaded by OPNsense itself.')];
    }

    /** template defaults */
    public const TEMPLATE_DEFAULT = ['cameras' => 'light'];
    public const DEFAULT = 'balanced';

    public static function templateDefault(string $template): string
    {
        return self::TEMPLATE_DEFAULT[$template] ?? self::DEFAULT;
    }

    public static function levelName(string $level): string
    {
        return match ($level) {
            'off' => Text::t('Off'),
            'malware' => Text::t('Malware and phishing only'),
            'light' => Text::t('Light'),
            'strict' => Text::t('Strict'),
            default => Text::t('Balanced'),
        };
    }

    public static function levelLine(string $level): string
    {
        return match ($level) {
            'off' => Text::t('No DNS filter. Malware and phishing sites are not blocked either.'),
            'malware' => Text::t('Blocks known malware and phishing sites only.'),
            'light' => Text::t('Malware and phishing, plus the worst ads and trackers. For small routers.'),
            'strict' => Text::t('More ads and trackers, also the ones built into phones and computers. Some sites or apps may break.'),
            default => Text::t('Malware, phishing, ads and trackers, and ways around the filter. Recommended.'),
        };
    }

    public static function stronger(string $a, string $b): bool
    {
        return array_search($a, self::LEVELS, true) > array_search($b, self::LEVELS, true);
    }

    /** the fields "Own DNS filter settings" covers */
    public const OWN_FIELDS = ['dns_filter', 'dns_allow', 'dns_block'];
    /** templates whose networks always start with their own settings (Kids) */
    public const OWN_TEMPLATES = ['kids'];

    /** Unbound loads a new list file at the first lookup after a minute; later than this it is stuck */
    public const LOAD_WAIT = 600;
    /** fewer names than this in a loaded filter: its downloads failed (only the filter's own names are left) */
    public const MIN_NAMES = 1000;
    /** such a filter is "loading" this long after its build, then "not up to date" */
    public const LOADING_SECONDS = 1800;

    /** a file time ahead of the clock (the clock went back) is judged by Unbound's load alone */
    public static function listsState(int $built, int $loaded, bool $broken, int $now): string
    {
        if ($built === 0) {
            return 'missing';
        }
        if ($broken) {
            return 'broken';
        }
        if ($loaded > 0 && ($loaded >= $built - 2 || $built > $now + 60)) {
            return 'ok';
        }
        if ($now - $built < self::LOAD_WAIT || $built > $now) {
            return $loaded === 0 ? 'first' : 'loading';
        }
        return 'stuck';
    }

    /** without router-wide settings every network has its own */
    public static function hasRouterWide(array $settings): bool
    {
        return array_key_exists('dns_filter', $settings);
    }

    /** networks on the router-wide settings share one policy, so the lists are in memory once */
    public static function effective(array $net, array $settings): array
    {
        if (!empty($net['dns_own']) || !self::hasRouterWide($settings)) {
            return $net;
        }
        foreach (self::OWN_FIELDS as $f) {
            $net[$f] = (string)($settings[$f] ?? ($f === 'dns_filter' ? self::DEFAULT : ''));
        }
        return $net;
    }

    /** the untagged LAN as a network (Trusted by definition): its own settings or the router-wide ones */
    public static function lan(array $settings): array
    {
        return self::effective(['dns_own' => !empty($settings['lan_dns_own']), 'template' => 'trusted', 'force_dns' => false,
            'dns_filter' => (string)($settings['lan_dns_filter'] ?? self::DEFAULT),
            'dns_allow' => (string)($settings['lan_dns_allow'] ?? ''),
            'dns_block' => (string)($settings['lan_dns_block'] ?? '')], $settings);
    }

    /**
     * the DNS card's filter line must not hide differences:
     * "Filter: Balanced in 3 networks · Guests: Strict (own settings)"
     */
    public static function summary(array $settings, array $networks, ?string $count = null): array
    {
        $F = self::class;
        $rows = [['name' => Text::t('LAN'), 'own' => !empty($settings['lan_dns_own']), 'level' => (string)$F::lan($settings)['dns_filter']]];
        foreach ($networks as $net) {
            if (($net['state'] ?? '') !== 'deleting') {
                $rows[] = ['name' => (string)$net['name'], 'own' => !empty($net['dns_own']),
                    'level' => (string)$F::effective($net, $settings)['dns_filter'], 'kids' => ($net['template'] ?? '') === 'kids'];
            }
        }
        $total = count($rows);
        $off = count(array_filter($rows, fn($r) => $r['level'] === 'off'));
        if ($off === $total) {
            return [false, Text::t('Filter off'), $off];
        }
        $routerWide = $F::hasRouterWide($settings);
        $shared = $routerWide ? array_values(array_filter($rows, fn($r) => !$r['own'])) : [];
        $own = $routerWide ? array_values(array_filter($rows, fn($r) => $r['own'])) : $rows;
        $parts = [];
        if ($shared !== []) {
            $level = $F::levelName((string)($settings['dns_filter'] ?? 'balanced'));
            $parts[] = count($shared) === $total
                ? Text::n('Filter: %2$s in %1$d network', 'Filter: %2$s in all %1$d networks', $total, $level)
                : Text::n('Filter: %2$s in %1$d network', 'Filter: %2$s in %1$d networks', count($shared), $level);
            $parts[] = $count;
        }
        if ($own !== [] && !$routerWide && count(array_unique(array_column($own, 'level'))) === 1) {
            // no router-wide settings: every network has its own, all the same level
            $parts[] = Text::n('Filter: %2$s in %1$d network', 'Filter: %2$s in all %1$d networks', $total, $F::levelName($own[0]['level']));
        } else {
            foreach ($own as $r) {
                // a Kids network says what it adds on top of its level, like the DNS page
                $parts[] = !empty($r['kids']) && $r['level'] !== 'off'
                    ? Text::t('%s: %s + adult sites + SafeSearch (own settings)', $r['name'], $F::levelName($r['level']))
                    : Text::t('%s: %s (own settings)', $r['name'], $F::levelName($r['level']));
            }
        }
        return [$off === 0, implode(' · ', array_filter($parts, fn($p) => $p !== null)), $off];
    }

    /** "Router-wide" or "Own: Strict" (DNS page, network list) */
    public static function sourceText(array $net, array $settings): string
    {
        if (empty($net['dns_own']) && self::hasRouterWide($settings)) {
            return Text::t('Router-wide');
        }
        return Text::t('Own: %s', self::levelName((string)($net['dns_filter'] ?? self::DEFAULT)));
    }

    /**
     * migration to router-wide settings: the most common combination of level and lists
     * among the LAN and the networks (the LAN wins a tie, then the first network)
     */
    public static function mostCommon(array $nets): array
    {
        $count = [];
        $combo = [];
        foreach ($nets as $net) {
            $c = self::combo($net);
            $key = json_encode($c);
            $count[$key] = ($count[$key] ?? 0) + 1;
            $combo[$key] = $c;
        }
        if ($count === []) {
            return ['dns_filter' => self::DEFAULT, 'dns_allow' => '', 'dns_block' => ''];
        }
        $best = array_key_first($count);
        foreach ($count as $key => $n) {
            if ($n > $count[$best]) {
                $best = $key;
            }
        }
        return $combo[$best];
    }

    /** level and lists of a network, normalised, for comparing (migration) */
    public static function combo(array $net): array
    {
        $level = in_array($net['dns_filter'] ?? '', self::LEVELS, true) ? (string)$net['dns_filter'] : self::DEFAULT;
        return ['dns_filter' => $level, 'dns_allow' => self::store(self::domains((string)($net['dns_allow'] ?? ''))),
            'dns_block' => self::store(self::domains((string)($net['dns_block'] ?? '')))];
    }

    /** each distinct set of lists once, plus a copy per different allowlist */
    public static function memoryMb(array $policies): int
    {
        return (int)array_sum(array_column($policies, 'mb'));
    }

    /** the verdict for one name from "unbound domain test": keyed by name since 26.7.11, flat before */
    public static function matchFor(string $domain, mixed $raw): ?array
    {
        $m = is_array($raw) && is_array($raw[$domain] ?? null) ? $raw[$domain] : $raw;
        return is_array($m) && in_array($m['action'] ?? null, ['Block', 'Pass'], true) ? $m : null;
    }

    /** "Check a domain": the answer in plain words for one network; null when the lookup gave no verdict */
    public static function checkAnswer(string $domain, array $net, ?array $match): ?array
    {
        $name = (string)($net['name'] ?? '');
        foreach (self::domains((string)($net['dns_allow'] ?? '')) as $a) {
            if (self::covers($a, $domain)) {
                return ['result' => 'allowed', 'can_allow' => false,
                    'line' => Text::t('Allowed in %s', $name),
                    'why' => $a === $domain ? Text::t('It is on the Always allow list.')
                        : Text::t('%s is on the Always allow list, and that covers its subdomains.', $a)];
            }
        }
        foreach (self::domains((string)($net['dns_block'] ?? '')) as $b) {
            if (self::covers($b, $domain)) {
                return ['result' => 'blocked', 'can_allow' => false,
                    'line' => Text::t('Blocked in %s', $name),
                    'why' => $b === $domain ? Text::t('It is on the Always block list. Remove it there to allow it again.')
                        : Text::t('%s is on the Always block list, and that covers its subdomains. Remove it there to allow it again.', $b)];
            }
        }
        if (($net['dns_filter'] ?? '') === 'off') {
            return ['result' => 'open', 'can_allow' => false, 'line' => Text::t('Not blocked in %s', $name),
                'why' => Text::t('The DNS filter is off in this network.')];
        }
        if ($match === null) {
            return null;
        }
        if ($match['action'] !== 'Block') {
            return ['result' => 'open', 'can_allow' => false, 'line' => Text::t('Not blocked in %s', $name),
                'why' => Text::t('It is not on the lists of the "%s" level.', self::levelName((string)($net['dns_filter'] ?? self::DEFAULT)))];
        }
        $policy = (array)($match['policy'] ?? []);
        $descr = (string)($policy['description'] ?? '');
        if (str_starts_with($descr, Names::MARKER . ' iCloud Private Relay off')) {
            return ['result' => 'blocked', 'can_allow' => false, 'line' => Text::t('Blocked in %s', $name),
                'why' => Text::t('iCloud Private Relay is turned off in networks with "Force router DNS", so devices use the router\'s DNS filter.')];
        }
        if (!str_starts_with($descr, Names::MARKER)) {
            return ['result' => 'blocked', 'can_allow' => false, 'line' => Text::t('Blocked in %s', $name),
                'why' => Text::t('By the blocklist "%s", set up in OPNsense outside CalmWall.', $descr)];
        }
        $list = trim((string)($policy['bl'] ?? ''));
        return ['result' => 'blocked', 'can_allow' => true, 'line' => Text::t('Blocked in %s', $name),
            'why' => $list !== ''
                ? Text::t('By the "%s" level (list: %s).', self::levelName((string)$net['dns_filter']), $list)
                : Text::t('By the "%s" level.', self::levelName((string)$net['dns_filter']))];
    }

    /** "ads.example.com" from what the user typed ("https://Ads.Example.com/x" too); null if it is not a name */
    public static function domainFrom(string $typed): ?string
    {
        $d = strtolower(trim($typed));
        $d = preg_replace('#^[a-z]+://#', '', $d);
        $d = rtrim(explode('/', explode('?', $d)[0])[0], '.');
        $d = explode(':', $d)[0];
        return self::isDomain($d) ? $d : null;
    }

    /** the built-in list keys and extra URLs one network gets */
    public static function listsFor(array $net): array
    {
        $level = in_array($net['dns_filter'] ?? '', self::LEVELS, true) ? $net['dns_filter'] : self::DEFAULT;
        if ($level === 'off') {
            return ['types' => [], 'urls' => []];
        }
        $types = self::LISTS[$level];
        if (!empty($net['force_dns'])) {
            $types = array_merge($types, self::FORCE_DNS);
        }
        if (($net['template'] ?? '') === 'kids') {
            $types = array_merge($types, self::KIDS);
        }
        $types = array_values(array_unique($types));
        sort($types);
        return ['types' => $types, 'urls' => $level === 'strict' ? self::STRICT_URLS : []];
    }

    /** one domain name: Latin letters, digits, hyphens, at least one dot; no wildcards or patterns */
    private const DOMAIN = '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?$/';

    /** the entries of a stored list; commas or spaces: data stored by older versions */
    private static function entries(string $text): array
    {
        return preg_split('/[\s,;]+/', strtolower(trim($text)), -1, PREG_SPLIT_NO_EMPTY);
    }

    public static function isDomain(string $d): bool
    {
        return strlen($d) <= 253 && preg_match(self::DOMAIN, $d) === 1;
    }

    /** stored list -> sorted unique valid domains ("Example.com." -> "example.com") */
    public static function domains(string $text): array
    {
        $out = [];
        foreach (self::entries($text) as $d) {
            $d = rtrim($d, '.');
            if (self::isDomain($d)) {
                $out[] = $d;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** domains as stored: one per line */
    public static function store(array $domains): string
    {
        return implode("\n", $domains);
    }

    /** invalid entries of a list, for the form */
    public static function invalidDomains(string $text): array
    {
        return array_values(array_filter(self::entries($text), fn($d) => !self::isDomain(rtrim($d, '.'))));
    }

    /** true when $a is $b or one of its subdomains */
    public static function covers(string $parent, string $d): bool
    {
        return $d === $parent || str_ends_with($d, '.' . $parent);
    }

    /**
     * no domain in both lists or under one of the other list: OPNsense checks the allowlist per
     * policy, so the result would depend on the order of the policies
     */
    public static function listProblem(string $allow, string $block): ?string
    {
        foreach ([['allow', $allow], ['block', $block]] as [$which, $text]) {
            $bad = self::invalidDomains($text);
            if ($bad !== []) {
                return Text::t('Not a domain name: %s. Enter names like example.com (Latin letters, digits, hyphens and dots; no * or patterns).',
                    implode(', ', array_slice($bad, 0, 3)));
            }
        }
        foreach (self::domains($allow) as $a) {
            foreach (self::domains($block) as $b) {
                if (self::covers($a, $b) || self::covers($b, $a)) {
                    return $a === $b
                        ? Text::t('%s is in both lists. Keep it in "Always allow" or in "Always block".', $a)
                        : Text::t('%s and %s overlap: one is part of the other. Keep only one of them.', $a, $b);
                }
            }
        }
        return null;
    }

    /**
     * OPNsense matches allowlist regexes from the start of the name: "(.*\.)?example\.com$" is the
     * domain and its subdomains, never "example.com.evil.net" or "badexample.com"
     */
    public static function allowPattern(string $domain): string
    {
        return '(.*\\.)?' . str_replace('.', '\\.', $domain) . '$';
    }

    /** "LAN: never block x", "LAN: stop blocking y", ... for the "What will be done" panel */
    public static function listSteps(string $name, array $before, array $after): array
    {
        $steps = [];
        $diff = fn($field) => [
            array_values(array_diff(self::domains((string)($after[$field] ?? '')), self::domains((string)($before[$field] ?? '')))),
            array_values(array_diff(self::domains((string)($before[$field] ?? '')), self::domains((string)($after[$field] ?? '')))),
        ];
        [$added, $removed] = $diff('dns_allow');
        foreach ($added as $d) {
            $steps[] = Text::t('%s: never block %s (and its subdomains)', $name, $d);
        }
        foreach ($removed as $d) {
            $steps[] = Text::t('%s: stop allowing %s', $name, $d);
        }
        [$added, $removed] = $diff('dns_block');
        foreach ($added as $d) {
            $steps[] = Text::t('%s: always block %s (and its subdomains)', $name, $d);
        }
        foreach ($removed as $d) {
            $steps[] = Text::t('%s: stop blocking %s', $name, $d);
        }
        return $steps;
    }

    /**
     * Always-block policies are separate and hold only the typed names, so they never copy the big
     * lists; a different allowlist does need its own copy
     */
    public static function desired(array $sources, string $suffix = ''): array
    {
        $groups = [];
        foreach ($sources as $id => $src) {
            if (($src['subnet'] ?? '') === '') {
                continue;
            }
            $l = self::listsFor($src['net']);
            if ($l['types'] !== []) {
                $allow = self::domains((string)($src['net']['dns_allow'] ?? ''));
                $sig = json_encode([$l['types'], $l['urls'], $allow]);
                $groups[$sig] ??= ['kind' => 'filter', 'types' => $l['types'], 'urls' => $l['urls'], 'allow' => $allow,
                    'block' => [], 'members' => []];
                $groups[$sig]['members'][$id] = $src;
            }
            $block = self::domains((string)($src['net']['dns_block'] ?? ''));
            if ($block !== []) {
                $sig = json_encode(['block', $block]);
                $groups[$sig] ??= ['kind' => 'block', 'types' => [], 'urls' => [], 'allow' => [], 'block' => $block, 'members' => []];
                $groups[$sig]['members'][$id] = $src;
            }
        }
        // same lists, other allowlist: a copy of the lists; the group without (or with the
        // fewest) allowed domains counts as the original, the others say what they cost
        $byLists = [];
        foreach ($groups as $sig => $g) {
            if ($g['kind'] === 'filter') {
                $byLists[json_encode([$g['types'], $g['urls']])][$sig] = count($g['allow']);
            }
        }
        foreach ($byLists as $sigs) {
            asort($sigs);
            foreach (array_slice(array_keys($sigs), 1) as $sig) {
                $groups[$sig]['copy'] = true;
            }
        }
        $out = [];
        foreach ($groups as $sig => $g) {
            $out += self::policy($sig, $g, $suffix);
        }
        $out += self::relay($sources, $out);
        ksort($out);
        return $out;
    }

    /** Apple's documented names: "no such name" turns iCloud Private Relay off */
    public const RELAY_NAMES = ['mask.icloud.com', 'mask-h2.icloud.com'];

    /**
     * NXDOMAIN makes Apple devices drop Private Relay; OPNsense checks the policy with the smallest
     * networks first, so pieces one size smaller win over the DoH list's 0.0.0.0 answer
     */
    private static function relay(array $sources, array $policies): array
    {
        $nets = [];
        $names = [];
        foreach ($sources as $id => $src) {
            if (!empty($src['net']['force_dns']) && ($src['subnet'] ?? '') !== '') {
                $nets[] = (string)$src['subnet'];
                $names[$id] = (string)$src['name'];
            }
        }
        if ($nets === []) {
            return [];
        }
        $target = 0;
        foreach (array_merge($nets, ...array_map(fn($p) => explode(',', $p['fields']['source_nets']), array_values($policies))) as $n) {
            $target = max($target, (int)explode('/', $n)[1]);
        }
        $pieces = self::split($nets, min(32, $target + 1));
        if ($pieces === null) {
            return []; // more than 256 pieces: left to the DoH list's 0.0.0.0 answer
        }
        asort($names);
        $who = implode(', ', $names);
        return ['dnsbl:relay' => [
            'network' => null,
            'about' => array_values(array_filter(array_keys($names), fn($id) => $id !== 'lan')),
            'step' => Text::t('turn off iCloud Private Relay for %s (it would go around the DNS filter)', $who),
            'fields' => [
                'enabled' => '1', 'type' => '', 'lists' => '', 'allowlists' => '',
                'blocklists' => implode(',', self::RELAY_NAMES), 'wildcards' => '',
                'source_nets' => implode(',', $pieces), 'address' => '', 'nxdomain' => '1', 'cache_ttl' => '72000',
                'description' => mb_substr(Names::MARKER . ' iCloud Private Relay off: ' . $who, 0, 255),
            ],
        ]];
    }

    /** networks cut into pieces of one prefix length; null when that needs more than 256 pieces */
    private static function split(array $nets, int $prefix): ?array
    {
        $out = [];
        foreach ($nets as $n) {
            [$addr, $bits] = explode('/', $n);
            if ((int)$bits > $prefix) {
                return null;
            }
            $count = 1 << ($prefix - (int)$bits);
            if (count($out) + $count > 256) {
                return null;
            }
            $start = ip2long(Ip4::network($addr, (int)$bits));
            for ($i = 0; $i < $count; $i++) {
                $out[] = long2ip($start + $i * (1 << (32 - $prefix))) . '/' . $prefix;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** extra memory of one more copy of a level's lists (for a different allowlist) */
    public static function copyMb(string $level, bool $kids = false): int
    {
        $mb = (self::MEASURED[$level][1] ?? 0) + ($kids ? self::KIDS_MEASURED[1] : 0);
        return (int)round($mb * self::COPY_SHARE);
    }

    private static function policy(string $sig, array $g, string $suffix): array
    {
        uasort($g['members'], fn($a, $b) => strcmp((string)$a['name'], (string)$b['name']));
        $names = implode(', ', array_column($g['members'], 'name'));
        $nets = self::equalSized(array_values(array_unique(array_column($g['members'], 'subnet'))));
        if ($nets === null) {
            // too many pieces: one policy per size instead (costs memory)
            $out = [];
            foreach (self::bySize($g) as $size => $members) {
                $out += self::policy($sig, ['members' => $members] + $g, "$suffix-$size");
            }
            return $out;
        }
        $block = $g['kind'] === 'block';
        $level = (string)(reset($g['members'])['net']['dns_filter'] ?? self::DEFAULT);
        $kids = in_array('oisd2', $g['types'], true);
        return [($block ? 'dnsbl:block:' : 'dnsbl:') . substr(hash('sha256', $sig), 0, 12) . $suffix => [
            'network' => null,
            // measured memory of this policy (memoryMb); the typed always-block names cost nothing
            'mb' => $block ? 0 : (!empty($g['copy']) ? self::copyMb($level, $kids)
                : (self::MEASURED[$level][1] ?? 0) + ($kids ? self::KIDS_MEASURED[1] : 0)),
            'about' => array_values(array_filter(array_keys($g['members']), fn($id) => $id !== 'lan')),
            'step' => $block
                ? Text::t('Always block %s for %s', implode(', ', $g['block']), $names)
                : (!empty($g['copy'])
                    ? Text::t('DNS filter "%s" for %s, with its own copy of the lists because of its allowed domains (about %s more memory)',
                        self::levelName($level), $names, self::size(self::copyMb($level, in_array('oisd2', $g['types'], true))))
                    : Text::t('DNS filter "%s" for %s', self::levelName($level), $names)),
            'fields' => [
                'enabled' => '1', 'type' => implode(',', $g['types']), 'lists' => implode(',', $g['urls']),
                'allowlists' => implode(',', array_map([self::class, 'allowPattern'], $g['allow'])), 'blocklists' => '',
                // "wildcards": the name and all its subdomains (OPNsense custom block domains)
                'wildcards' => implode(',', $g['block']),
                'source_nets' => implode(',', $nets), 'address' => '', 'nxdomain' => '0', 'cache_ttl' => '72000',
                'description' => mb_substr(Names::MARKER . ($block ? ' DNS block: ' : ' DNS filter: ') . $names, 0, 255),
            ],
        ]];
    }

    /**
     * OPNsense wants equally sized networks in one policy, and a second policy costs the memory
     * twice: 10.57.1.0/24 next to a /25 -> 10.57.1.0/25 + 10.57.1.128/25
     */
    public static function equalSized(array $nets): ?array
    {
        $prefixes = array_map(fn($n) => (int)explode('/', $n)[1], $nets);
        $target = max($prefixes ?: [0]);
        $out = [];
        foreach ($nets as $n) {
            [$addr, $bits] = explode('/', $n);
            $pieces = 1 << ($target - (int)$bits);
            if (count($out) + $pieces > 256) {
                return null;
            }
            $start = ip2long(Ip4::network($addr, (int)$bits));
            $step = 1 << (32 - $target);
            for ($i = 0; $i < $pieces; $i++) {
                $out[] = long2ip($start + $i * $step) . '/' . $target;
            }
        }
        $out = array_values(array_unique($out));
        sort($out);
        return $out;
    }

    /** the members of a group, split by network size (the fallback of equalSized) */
    private static function bySize(array $g): array
    {
        $parts = [];
        foreach ($g['members'] as $id => $src) {
            $parts[(int)explode('/', (string)$src['subnet'])[1]][$id] = $src;
        }
        return $parts;
    }

    /** unbound.dnsbl.blocklist fields compared for "changed" and "drift" */
    public const FIELDS = ['enabled', 'type', 'lists', 'allowlists', 'blocklists', 'wildcards', 'source_nets', 'address',
        'nxdomain', 'cache_ttl', 'description'];
}
