<?php
/**
 * Site Failure Alerts — e-mails the shop owner when the shop fails quietly.
 *
 * @author    Agency Resource Keeper <support@ark-manager.com>
 * @copyright 2026 Agency Resource Keeper
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

require_once __DIR__ . '/classes/SfwRules.php';
require_once __DIR__ . '/classes/SfwReadings.php';

class SiteFailureAlerts extends Module
{
    const EVERY = 900;

    const LABELS = [
        'orders' => 'Orders',
        'stuck' => 'Waiting orders',
        'payment' => 'Payments',
        'forms' => 'Contact form',
        'mail' => 'E-mail',
        'home' => 'Home page',
        'admin' => 'SuperAdmin employees',
    ];

    public function __construct()
    {
        $this->name = 'sitefailurealerts';
        $this->tab = 'administration';
        $this->version = '0.1.0';
        $this->author = 'Agency Resource Keeper';
        $this->need_instance = 0;
        $this->ps_versions_compliancy = ['min' => '1.7.8.0', 'max' => '9.99.99'];
        $this->bootstrap = true;
        parent::__construct();
        $this->displayName = $this->l('Site Failure Alerts');
        $this->description = $this->l('E-mails you when the shop fails quietly: no new orders, paid orders left waiting, payment errors, a silent contact form, failing e-mails, a blank home page, a new SuperAdmin.');
    }

    public function install()
    {
        return parent::install()
            && $this->registerHook('actionDispatcherAfter')
            && $this->registerHook('displayDashboardTop')
            && Configuration::updateGlobalValue('SFW_SETTINGS', json_encode(SfwRules::defaults()))
            && Configuration::updateGlobalValue('SFW_TOKEN', Tools::passwdGen(32));
    }

    public function uninstall()
    {
        foreach (['SFW_SETTINGS', 'SFW_STATE', 'SFW_LAST_LOOK', 'SFW_TOKEN', 'SFW_RECIPIENTS', 'SFW_HOME_URL'] as $k) {
            Configuration::deleteByName($k);
        }

        return parent::uninstall();
    }

    public function settings()
    {
        return SfwRules::normalise(json_decode((string) Configuration::getGlobalValue('SFW_SETTINGS'), true));
    }

    public function recipients()
    {
        $raw = (string) Configuration::getGlobalValue('SFW_RECIPIENTS');
        if (trim($raw) === '') {
            $raw = (string) Configuration::get('PS_SHOP_EMAIL');
        }
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $a) {
            if ($a !== '' && Validate::isEmail($a)) {
                $out[] = $a;
            }
        }

        return array_values(array_unique($out));
    }

    public function homeUrl()
    {
        $u = (string) Configuration::getGlobalValue('SFW_HOME_URL');

        return $u !== '' ? $u : Context::getContext()->link->getPageLink('index', true);
    }

    public function state()
    {
        $s = json_decode((string) Configuration::getGlobalValue('SFW_STATE'), true);

        return is_array($s) ? $s : [];
    }

    /** At most every 15 minutes, after the page has been sent, a visit runs the checks. */
    public function hookActionDispatcherAfter($params)
    {
        $now = time();
        if ((int) Configuration::getGlobalValue('SFW_LAST_LOOK') > $now - self::EVERY) {
            return;
        }
        Configuration::updateGlobalValue('SFW_LAST_LOOK', $now);
        $self = $this;
        register_shutdown_function(function () use ($self, $now) {
            if (function_exists('fastcgi_finish_request')) {
                @fastcgi_finish_request();
            }
            try {
                $self->run('web', $now);
            } catch (\Throwable $e) {
                PrestaShopLogger::addLog('Site Failure Alerts could not run: ' . $e->getMessage(), 2, null, 'SiteFailureAlerts');
            }
        });
    }

    /** Open problems on the back office dashboard. */
    public function hookDisplayDashboardTop($params)
    {
        $texts = isset($this->state()['texts']) ? (array) $this->state()['texts'] : [];
        if (!$texts) {
            return '';
        }
        $html = '<div class="alert alert-warning"><strong>' . $this->l('Site Failure Alerts') . '</strong><ul>';
        foreach ($texts as $k => $t) {
            $html .= '<li>' . htmlspecialchars((isset(self::LABELS[$k]) ? self::LABELS[$k] : $k) . ' — ' . $t, ENT_QUOTES, 'UTF-8') . '</li>';
        }

        return $html . '</ul></div>';
    }

    public function run($source, $now = null)
    {
        $now = $now === null ? time() : (int) $now;
        $db = Db::getInstance();
        $lock = 'sfw_' . _DB_NAME_;
        if ((int) $db->getValue('SELECT GET_LOCK(\'' . pSQL($lock) . '\', 0)') !== 1) {
            return ['ran' => false];
        }
        try {
            $st = $this->state();
            $settings = $this->settings();
            $readings = (new SfwReadings())->collect($settings, $this->homeUrl(), $now);
            $ev = SfwRules::evaluate($readings, $settings, isset($st['memory']) ? (array) $st['memory'] : []);
            $open = isset($st['open']) ? (array) $st['open'] : [];
            $d = SfwRules::diff($ev['problems'], $open, $now);
            $sent = false;
            if ($d['new'] || $d['cleared']) {
                $sent = $this->tell($d['new'], $d['cleared'], $ev['problems']);
                if (!$sent) {
                    $d['open'] = $open;
                }
            }
            $texts = [];
            foreach ($ev['problems'] as $k => $p) {
                if (!$p['event']) {
                    $texts[$k] = $p['text'];
                }
            }
            Configuration::updateGlobalValue('SFW_STATE', json_encode([
                'open' => $d['open'],
                'texts' => $texts,
                'memory' => ($sent || (!$d['new'] && !$d['cleared'])) ? $ev['state'] : (isset($st['memory']) ? $st['memory'] : []),
                'last_run' => $now,
                'last_from' => $source,
            ]));

            return ['ran' => true, 'problems' => array_map(function ($p) { return $p['text']; }, $ev['problems']), 'new' => $d['new'], 'cleared' => $d['cleared'], 'sent' => $sent];
        } finally {
            $db->getValue('SELECT RELEASE_LOCK(\'' . pSQL($lock) . '\')');
        }
    }

    private function tell(array $new, array $cleared, array $all)
    {
        $lines = [];
        foreach ($new as $k => $t) {
            $lines[] = '• ' . (isset(self::LABELS[$k]) ? self::LABELS[$k] : $k) . ' — ' . $t;
        }
        foreach ($cleared as $k) {
            $lines[] = '✓ ' . (isset(self::LABELS[$k]) ? self::LABELS[$k] : $k) . ' — back to normal.';
        }
        $still = array_diff_key($all, $new);
        if ($still) {
            $lines[] = '';
            $lines[] = 'Still open:';
            foreach ($still as $k => $p) {
                $lines[] = '• ' . (isset(self::LABELS[$k]) ? self::LABELS[$k] : $k) . ' — ' . $p['text'];
            }
        }
        $subject = $new
            ? sprintf('%d silent %s found', count($new), count($new) === 1 ? 'failure' : 'failures')
            : 'back to normal';

        return $this->send($subject, implode("\n", $lines));
    }

    public function send($subject, $body)
    {
        $to = $this->recipients();
        if (!$to) {
            PrestaShopLogger::addLog('Site Failure Alerts: no recipients — ' . $subject, 2, null, 'SiteFailureAlerts');

            return true;
        }
        $body .= "\n\n— Site Failure Alerts on " . Configuration::get('PS_SHOP_NAME') . "\n\n"
            . "Looking after many client shops? Agency Resource Keeper reads every site and server\n"
            . "against its own normal and gives your team one prioritised list: https://www.ark-manager.com/\n";
        $idLang = (int) Configuration::get('PS_LANG_DEFAULT');
        $ok = true;
        foreach ($to as $addr) {
            $r = Mail::send(
                $idLang,
                'sfw_alert',
                $subject,
                ['{sfw_body}' => $body, '{sfw_body_html}' => nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'))],
                $addr,
                null,
                null,
                null,
                null,
                null,
                __DIR__ . '/mails/',
                false
            );
            $ok = $ok && (bool) $r;
        }

        return $ok;
    }

    /** Settings page. */
    public function getContent()
    {
        $out = '';
        if (Tools::isSubmit('sfw_save')) {
            $en = [];
            foreach (SfwRules::CHECKS as $c) {
                $en[$c] = (bool) Tools::getValue('sfw_check_' . $c);
            }
            $s = SfwRules::normalise([
                'enabled' => $en,
                'orders_hours' => Tools::getValue('orders_hours'),
                'stuck_days' => Tools::getValue('stuck_days'),
                'payment_errors_24h' => Tools::getValue('payment_errors_24h'),
                'forms_hours' => Tools::getValue('forms_hours'),
                'mail_failed_min' => Tools::getValue('mail_failed_min'),
            ]);
            Configuration::updateGlobalValue('SFW_SETTINGS', json_encode($s));
            Configuration::updateGlobalValue('SFW_RECIPIENTS', trim((string) Tools::getValue('recipients')));
            $home = trim((string) Tools::getValue('home_url'));
            Configuration::updateGlobalValue('SFW_HOME_URL', ($home === '' || Validate::isAbsoluteUrl($home)) ? $home : '');
            $out .= $this->displayConfirmation($this->l('Settings saved.'));
        } elseif (Tools::isSubmit('sfw_test')) {
            $out .= $this->send('test', 'This is a test. When a silent failure is found, the alert will arrive like this one.')
                ? $this->displayConfirmation($this->l('Test e-mail sent to') . ' ' . implode(', ', $this->recipients()))
                : $this->displayError($this->l('The test e-mail could not be sent: check Advanced Parameters → E-mail.'));
        } elseif (Tools::isSubmit('sfw_check')) {
            $r = $this->run('admin');
            $out .= empty($r['ran'])
                ? $this->displayWarning($this->l('Another check is running right now.'))
                : $this->displayConfirmation($r['problems'] ? sprintf($this->l('%d silent failure(s) found.'), count($r['problems'])) : $this->l('No silent failures found.'));
        }

        $s = $this->settings();
        $st = $this->state();
        $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
        $labels = [
            'orders' => $this->l('No new orders'),
            'stuck' => $this->l('Paid orders waiting to be shipped'),
            'payment' => $this->l('Orders ending in "Payment error"'),
            'forms' => $this->l('Contact form went silent'),
            'mail' => $this->l('E-mails failing'),
            'home' => $this->l('Home page blank or not answering'),
            'admin' => $this->l('New SuperAdmin employee'),
        ];
        $html = '<form method="post" action="' . $e(AdminController::$currentIndex . '&configure=' . $this->name . '&token=' . Tools::getAdminTokenLite('AdminModules')) . '" class="defaultForm form-horizontal"><div class="panel">';
        $html .= '<h3>' . $e($this->l('Now')) . '</h3><ul>';
        $texts = isset($st['texts']) ? (array) $st['texts'] : [];
        foreach ($texts as $k => $t) {
            $html .= '<li>' . $e((isset(self::LABELS[$k]) ? self::LABELS[$k] : $k) . ' — ' . $t) . '</li>';
        }
        $html .= $texts ? '' : '<li>' . $e($this->l('No silent failures found.')) . '</li>';
        $html .= '</ul><p>' . $e(isset($st['last_run']) ? $this->l('Last check:') . ' ' . date('Y-m-d H:i', (int) $st['last_run']) : $this->l('Not checked yet.')) . '</p>';
        $html .= '<h3>' . $e($this->l('Settings')) . '</h3>';
        $html .= '<div class="form-group"><label class="control-label col-lg-3">' . $e($this->l('Send alerts to')) . '</label><div class="col-lg-6"><input type="text" name="recipients" value="' . $e(Configuration::getGlobalValue('SFW_RECIPIENTS')) . '" placeholder="' . $e(Configuration::get('PS_SHOP_EMAIL')) . '"></div></div>';
        foreach ($labels as $k => $l) {
            $html .= '<div class="form-group"><label class="control-label col-lg-3">' . $e($l) . '</label><div class="col-lg-6"><input type="checkbox" name="sfw_check_' . $k . '" value="1"' . (!empty($s['enabled'][$k]) ? ' checked' : '') . '></div></div>';
        }
        foreach (['orders_hours' => $this->l('Hours without a new order'), 'stuck_days' => $this->l('Days a paid order may wait'), 'payment_errors_24h' => $this->l('Payment errors in 24 hours'), 'forms_hours' => $this->l('Hours without a contact message'), 'mail_failed_min' => $this->l('Failed e-mails in 24 hours')] as $k => $l) {
            $html .= '<div class="form-group"><label class="control-label col-lg-3">' . $e($l) . '</label><div class="col-lg-2"><input type="number" name="' . $k . '" value="' . (int) $s[$k] . '"></div></div>';
        }
        $html .= '<div class="form-group"><label class="control-label col-lg-3">' . $e($this->l('Page to open (empty = the home page)')) . '</label><div class="col-lg-6"><input type="text" name="home_url" value="' . $e(Configuration::getGlobalValue('SFW_HOME_URL')) . '"></div></div>';
        $html .= '<p>' . $e($this->l('Optional: have a cron job call')) . ' <code>' . $e($this->context->link->getBaseLink() . 'modules/' . $this->name . '/cron.php?token=' . Configuration::getGlobalValue('SFW_TOKEN')) . '</code></p>';
        $html .= '<div class="panel-footer"><button type="submit" name="sfw_save" class="btn btn-default pull-right">' . $e($this->l('Save')) . '</button> <button type="submit" name="sfw_test" class="btn btn-default">' . $e($this->l('Send a test e-mail')) . '</button> <button type="submit" name="sfw_check" class="btn btn-default">' . $e($this->l('Check now')) . '</button></div></div></form>';

        return $out . $html;
    }
}
