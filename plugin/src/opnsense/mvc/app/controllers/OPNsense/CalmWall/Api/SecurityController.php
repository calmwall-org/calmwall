<?php

/*
 * Copyright (C) 2026 calmwall-org
 * SPDX-License-Identifier: PolyForm-Noncommercial-1.0.0
 */

namespace OPNsense\CalmWall\Api;

use OPNsense\Base\ApiControllerBase;
use OPNsense\CalmWall\Adapter\Backups;
use OPNsense\CalmWall\Adapter\Login;
use OPNsense\CalmWall\Adapter\PendingCode;
use OPNsense\CalmWall\Adapter\Tries;
use OPNsense\CalmWall\CalmWall;
use OPNsense\CalmWall\Engine\Ip4;
use OPNsense\CalmWall\Engine\Login as Rules;
use OPNsense\CalmWall\Engine\Text;
use OPNsense\Core\Backend;
use OPNsense\Core\Config;
use OPNsense\CalmWall\Engine\Secrets;

/**
 * Router login, only for a logged-in person: the change is confirmed by logging in again; the secret
 * and the password never go into a log, an event or a configd argument (Adapter\Login::writeRequest)
 */
class SecurityController extends ApiControllerBase
{
    use ReadOnlyGuard;
    use ApplyAfterSave;

    private const PENDING_DIR = '/conf/calmwall';
    private const PENDING_TTL = 600;
    private const MAX_TRIES = 5;

    public function getAction()
    {
        if (($no = Login::adminsOnly((string)$this->getUserName())) !== null) {
            return ['status' => 'failed', 'admins_only' => true, 'message' => $no];
        }
        $facts = Login::facts();
        $me = Login::sessionUser();
        $state = Rules::state($facts, $me !== '' ? $me : 'root');
        $networks = (new CalmWall())->networksArray();
        return ['status' => 'ok', 'reach' => Rules::adminReach($networks), 'login' => $state + [
            'user' => $me,
            'host' => $facts['host'],
            'recommended_session' => Rules::SESSION_MINUTES,
            'min_password' => Rules::MIN_PASSWORD,
            'off_ack' => (new CalmWall())->settingsArray()['login_off_ack'] ?? false,
        ]];
    }

    public function totpStartAction()
    {
        if (($bad = $this->refuse()) !== null) {
            return $bad;
        }
        $seed = Login::newSeed();
        $this->pending()->save(['seed' => $seed, 'verified' => 0, 'tries' => 0, 'time' => time()]);
        $facts = Login::facts();
        $me = Login::sessionUser();
        return ['status' => 'ok', 'seed' => $seed, 'uri' => Rules::otpUri($seed, $me, $facts['host'] ?: 'router'),
            'user' => $me, 'digits' => Rules::DIGITS];
    }

    public function totpVerifyAction()
    {
        if (($bad = $this->refuse()) !== null) {
            return $bad;
        }
        $code = (string)$this->request->getPost('code');
        switch ($this->pending()->guess(fn(string $seed) => Rules::verify($seed, $code, time()), self::MAX_TRIES)) {
            case 'expired':
                return ['status' => 'failed', 'message' => Text::t('Start again: the setup key is older than 10 minutes.')];
            case 'too_many':
                return ['status' => 'failed', 'message' => Text::t('Too many wrong codes. Start again with a new setup key.')];
            case 'wrong':
                return ['status' => 'failed', 'message' => Text::t('That code is not right. Check that the phone\'s time is correct and type the code the app shows now.')];
        }
        return ['status' => 'ok', 'message' => Text::t('The code is right. Nothing has changed yet.')];
    }

    public function protectAction()
    {
        if (($bad = $this->refuse()) !== null) {
            return $bad;
        }
        if (($bad = $this->currentPassword()) !== null) {
            return $bad;
        }
        $me = Login::sessionUser();
        $state = Rules::state(Login::facts(), $me);
        $password = (string)$this->request->getPost('password');
        $twoStep = $this->request->getPost('two_step') === '1';
        $p = $twoStep ? $this->pending()->load() : null;
        $req = ['two_step' => $twoStep, 'password' => $password !== '', 'verified' => (int)($p['verified'] ?? 0),
            'others_ok' => $this->request->getPost('others_ok') === '1'];
        $errors = Rules::preflight($state, $req, time());
        if ($password !== '' && ($problem = Rules::passwordProblem($password, (string)$this->request->getPost('repeat'))) !== null) {
            $errors[] = $problem;
        }
        if ($errors !== []) {
            return ['status' => 'failed', 'message' => implode(' ', $errors)];
        }
        Login::writeRequest(['user' => $me, 'password' => $password !== '' ? $password : null,
            'seed' => $twoStep ? (string)$p['seed'] : null, 'two_step' => $twoStep ? 'on' : null], Backups::callerTag());
        unset($password);
        $r = $this->run();
        if (($r['status'] ?? '') === 'ok') {
            $this->pending()->drop();
        }
        return $r;
    }

    public function offAction()
    {
        if (($bad = $this->refuse()) !== null) {
            return $bad;
        }
        if (($bad = $this->currentPassword()) !== null) {
            return $bad;
        }
        Login::writeRequest(['user' => Login::sessionUser(), 'two_step' => 'off'], Backups::callerTag());
        $r = $this->run();
        return ($r['status'] ?? '') === 'ok' ? $r + ['message' => Text::t('Two-step login is off. The router page asks for the password only.')] : $r;
    }

    public function sessionAction()
    {
        if (($bad = $this->refuse()) !== null) {
            return $bad;
        }
        if (($bad = $this->currentPassword()) !== null) {
            return $bad;
        }
        $minutes = (int)$this->request->getPost('minutes');
        if ($minutes < 5 || $minutes > 1440) {
            return ['status' => 'failed', 'message' => Text::t('Choose between 5 and 1440 minutes.')];
        }
        Login::writeRequest(['user' => Login::sessionUser(), 'session' => $minutes], Backups::callerTag());
        $r = $this->run();
        return ($r['status'] ?? '') === 'ok' ? $r + ['message' => Text::t('The router page now logs you out after %s minutes without activity.', $minutes)] : $r;
    }

    /**
     * block the router page in every network that is not Trusted (then the page applies with
     * networks/apply and its confirm window); refused when the user is in one of them
     */
    public function trustedOnlyAction()
    {
        return $this->saveAndApply(fn() => $this->trustedOnly(), fn($a) => ($a['status'] ?? '') === 'ok');
    }

    private function trustedOnly(): array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::adminsOnly((string)$this->getUserName())) !== null) {
            return ['status' => 'failed', 'admins_only' => true, 'message' => $no];
        }
        $mdl = new CalmWall();
        $networks = $mdl->networksArray();
        $reach = Rules::adminReach($networks);
        $problem = Rules::trustedOnlyProblem($reach, $this->callerNetwork($networks), $networks);
        if ($problem !== null) {
            return ['status' => 'failed', 'message' => $problem];
        }
        if (!Backups::beforeChange()) {
            return ['status' => 'failed', 'message' => Text::t('No backup could be made, so nothing was saved.')];
        }
        Config::getInstance()->lock();
        foreach (array_keys($reach['others']) as $uuid) {
            $node = $mdl->getNodeByReference('networks.network.' . $uuid);
            if ($node !== null) {
                $node->block_admin = '1';
            }
        }
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok', 'networks' => array_values($reach['others'])];
    }

    /** the CalmWall network the request comes from: a uuid, 'lan', or null */
    private function callerNetwork(array $networks): ?string
    {
        $ip = (string)$this->request->getClientAddress();
        if (!Ip4::isAddress($ip)) {
            return null;
        }
        foreach ($networks as $uuid => $n) {
            $p = Ip4::parseCidr((string)($n['subnet'] ?? ''));
            if ($p !== null && Ip4::contains($p[0], $p[1], $ip)) {
                return (string)$uuid;
            }
        }
        return 'lan';
    }

    public function ackOffAction()
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::adminsOnly((string)$this->getUserName())) !== null) {
            return ['status' => 'failed', 'admins_only' => true, 'message' => $no];
        }
        Config::getInstance()->lock();
        $mdl = new CalmWall();
        $mdl->settings->login_off_ack = $this->request->getPost('ack') === '1' ? '1' : '0';
        $mdl->serializeToConfig();
        Config::getInstance()->save();
        return ['status' => 'ok'];
    }

    /** POST, from a logged-in person (an API key cannot log in again to confirm) */
    private function refuse(): ?array
    {
        if (!$this->request->isPost()) {
            return ['status' => 'failed'];
        }
        if (($no = Login::adminsOnly((string)$this->getUserName())) !== null) {
            return ['status' => 'failed', 'admins_only' => true, 'message' => $no];
        }
        if (Login::sessionUser() === '') {
            return ['status' => 'failed', 'message' => Text::t('Change the router login on the router page itself, logged in as the person it is for.')];
        }
        return null;
    }

    private function run(): array
    {
        $caller = $this->request->getClientAddress() ?: '-';
        $out = (new Backend())->configdpRun('calmwall login', [$caller, Backups::callerTag(), Backups::userTag() ?: '-'], false, 120);
        $result = json_decode(trim((string)$out), true);
        if (!is_array($result)) {
            @unlink(Login::requestFile(Backups::callerTag()));
            return ['status' => 'error', 'message' => Text::t('The CalmWall engine did not answer: %s', Secrets::said((string)$out))];
        }
        return $result;
    }

    private function currentPassword(): ?array
    {
        $tries = new Tries(self::PENDING_DIR . '/pwtries-' . Backups::callerTag() . '.json', self::PENDING_TTL);
        if (!$tries->take(self::MAX_TRIES)) {
            return ['status' => 'failed', 'message' => Text::t('Too many wrong passwords. Wait 10 minutes and try again.')];
        }
        if (Rules::currentPassword(Login::passwordHash(Login::sessionUser()), (string)$this->request->getPost('current')) === 'wrong') {
            return ['status' => 'failed', 'current_password' => true, 'message' => Text::t('Your current password is not right.')];
        }
        $tries->reset();
        return null;
    }

    /** the secret being set up, per session (0600 on the router; never in the browser after the QR) */
    private function pending(): PendingCode
    {
        return new PendingCode(self::PENDING_DIR . '/totp-' . Backups::callerTag() . '.json', self::PENDING_TTL);
    }
}
