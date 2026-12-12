<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Adapter;

use OPNsense\CalmWall\Engine\Dns;
use OPNsense\Core\Backend;

/**
 * A real lookup through a DNS mode before CalmWall chooses it, run as root with a throwaway
 * libunbound config so nothing running changes; only the root's and a TLD's DNSSEC matter.
 */
final class DnsTest
{
    /** signed by the root and the TLD only; the second one only when the first failed fast (not a timeout) */
    public const SIGNED = ['org.', 'com.'];
    private const ANCHOR = '/var/unbound/root.key';
    private const CA = '/usr/local/etc/ssl/cert.pem';
    private const FIND = '/var/db/calmwall/dnsfind.json';

    /** root: does $mode resolve? ['ok' => bool, 'secure' => bool] */
    public static function probe(string $mode, array $settings): array
    {
        $dir = '/tmp/calmwall-dnstest-' . bin2hex(random_bytes(4));
        if (!@mkdir($dir, 0700)) {
            return ['ok' => false, 'secure' => false];
        }
        $conf = "server:\n  username: \"\"\n  chroot: \"\"\n  directory: \"$dir\"\n  tls-cert-bundle: \"" . self::CA . "\"\n";
        if (!empty($settings['dnssec']) && @copy(self::ANCHOR, "$dir/root.key")) {
            $conf .= "  trust-anchor-file: \"$dir/root.key\"\n";
        }
        if ($mode !== 'recursive') {
            $conf .= "forward-zone:\n  name: \".\"\n" . ($mode === 'dot' ? "  forward-tls-upstream: yes\n" : '');
            foreach (Dns::servers($settings) as [$ip, $name]) {
                $conf .= '  forward-addr: ' . ($mode === 'dot' ? "$ip@853#$name" : $ip) . "\n";
            }
        }
        file_put_contents("$dir/u.conf", $conf);
        $result = ['ok' => false, 'secure' => false];
        foreach (self::SIGNED as $zone) {
            $start = microtime(true);
            $out = (string)shell_exec('/usr/bin/timeout -f 8 /usr/local/sbin/unbound-host -v -C ' . escapeshellarg("$dir/u.conf")
                . ' -t SOA ' . escapeshellarg($zone) . ' 2>/dev/null');
            $result = self::hostVerdict($out);
            if ($result['ok']) {
                break;
            }
            if (microtime(true) - $start > 4) {
                break; // a timeout: the second name would only wait as long
            }
        }
        @unlink("$dir/u.conf");
        @unlink("$dir/root.key");
        @rmdir($dir);
        return $result;
    }

    /** unbound-host -v for a SOA: ['ok' => a record that is not bogus, 'secure' => validated] */
    public static function hostVerdict(string $out): array
    {
        $ok = preg_match('/ has SOA record /', $out) === 1 && stripos($out, 'bogus') === false;
        return ['ok' => $ok, 'secure' => $ok && str_contains($out, '(secure)')];
    }

    /** the way out: under a TLD, so no cache answers it (NSEC3 denials are not reused for other names) */
    public static function wayOutName(): string
    {
        return 'cw-' . bin2hex(random_bytes(4)) . '.org';
    }

    /** drill: an answer came ("does not exist" from the signed TLD is one; SERVFAIL, also for bogus, is not) */
    public static function drillAnswered(string $out): bool
    {
        return preg_match('/rcode: (NOERROR|NXDOMAIN)/', $out) === 1;
    }

    /** drill -D: Unbound validated the answer */
    public static function drillSecure(string $out): bool
    {
        return self::drillAnswered($out) && preg_match('/;; flags:[^;]*\bad\b/', $out) === 1;
    }

    /** does $mode (dot, plain, recursive) work with these settings' providers and DNSSEC? */
    public static function works(string $mode, array $settings): bool
    {
        $cf = !empty($settings['dot_cloudflare']);
        $q9 = !empty($settings['dot_quad9']);
        $r = json_decode(trim((string)(new Backend())->configdpRun('calmwall dnstest',
            [$mode, $cf === $q9 ? 'both' : ($cf ? 'cloudflare' : 'quad9'), !empty($settings['dnssec']) ? '1' : '0'])), true);
        return is_array($r) && !empty($r['ok']);
    }

    /** root: the settings a "calmwall dnstest" call describes */
    public static function argSettings(string $providers, string $dnssec): array
    {
        return ['dot_cloudflare' => $providers !== 'quad9', 'dot_quad9' => $providers !== 'cloudflare', 'dnssec' => $dnssec === '1'];
    }

    /**
     * The first mode of Dns::ORDER that works ['chosen' => mode|null, 'line' => sentence]. A result
     * younger than $maxAge seconds is reused (the wizard's preview and save ask the same question).
     */
    public static function find(array $settings, int $maxAge = 0): array
    {
        if ($maxAge > 0) {
            $c = json_decode((string)RootFile::read(self::FIND), true);
            if (is_array($c) && time() - (int)($c['time'] ?? 0) < $maxAge) {
                return $c;
            }
        }
        $chosen = null;
        foreach (Dns::ORDER as $mode) {
            if (self::works($mode, $settings)) {
                $chosen = $mode;
                break;
            }
        }
        $r = ['chosen' => $chosen, 'line' => Dns::chosenLine($chosen, $settings), 'time' => time()];
        RootFile::writePrivate(self::FIND, (string)json_encode($r));
        return $r;
    }
}
