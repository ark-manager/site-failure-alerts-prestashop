<?php
/**
 * Site Failure Alerts — what the checks read. Counts and dates only: never a customer name,
 * address, amount or message. A reading the shop cannot give is null ("not measured here").
 *
 * @author    Agency Resource Keeper <support@ark-manager.com>
 * @copyright 2026 Agency Resource Keeper
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
if (!defined('_PS_VERSION_')) {
    exit;
}

class SfwReadings
{
    public function collect(array $settings, $homeUrl, $now)
    {
        $on = $settings['enabled'];

        return [
            'orders' => (!empty($on['orders']) || !empty($on['stuck']) || !empty($on['payment'])) ? $this->orders($settings, $now) : null,
            'forms' => !empty($on['forms']) ? $this->forms($now) : null,
            'mail' => !empty($on['mail']) ? $this->mail($now) : null,
            'home' => !empty($on['home']) && $homeUrl !== '' ? $this->home($homeUrl) : null,
            'admins' => $this->admins(),
        ];
    }

    /** PrestaShop writes its dates in PHP's time zone: compare in the same one. */
    private static function at($ts)
    {
        return pSQL(date('Y-m-d H:i:s', (int) $ts));
    }

    private static function ageHours($date, $now)
    {
        if (!$date || $date === '0000-00-00 00:00:00') {
            return null;
        }
        $t = strtotime($date);

        return $t === false ? null : intdiv(max(0, $now - $t), 3600);
    }

    public function orders(array $s, $now)
    {
        try {
            $db = Db::getInstance(_PS_USE_SQL_SLAVE_);
            $row = $db->getRow('SELECT COUNT(*) AS n, MAX(date_add) AS last FROM `' . _DB_PREFIX_ . 'orders` WHERE valid = 1 AND date_add >= \'' . self::at($now - 30 * 86400) . '\'');
            $paid = array_filter([
                (int) Configuration::get('PS_OS_PAYMENT'),
                (int) Configuration::get('PS_OS_WS_PAYMENT'),
                (int) Configuration::get('PS_OS_PREPARATION'),
            ]);
            $stuck = $paid ? (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` WHERE current_state IN (' . implode(',', $paid) . ') AND date_add < \'' . self::at($now - $s['stuck_days'] * 86400) . '\'') : 0;
            $err = (int) Configuration::get('PS_OS_ERROR');
            $errors = $err ? (int) $db->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'orders` WHERE current_state = ' . $err . ' AND date_add >= \'' . self::at($now - 86400) . '\'') : 0;

            return [
                'n_30d' => (int) $row['n'],
                'last_age_h' => self::ageHours($row['last'], $now),
                'stuck' => $stuck,
                'payment_errors_24h' => $errors,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Messages sent through the contact form (customer threads). */
    public function forms($now)
    {
        try {
            $row = Db::getInstance(_PS_USE_SQL_SLAVE_)->getRow('SELECT COUNT(*) AS n, MAX(date_add) AS last FROM `' . _DB_PREFIX_ . 'customer_thread` WHERE date_add >= \'' . self::at($now - 30 * 86400) . '\'');

            return ['n_30d' => (int) $row['n'], 'last_age_h' => self::ageHours($row['last'], $now)];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** PrestaShop logs every failed send as "Swift Error: …" (severity 3). */
    public function mail($now)
    {
        try {
            $n = (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'log` WHERE message LIKE \'Swift Error%\' AND date_add >= \'' . self::at($now - 86400) . '\'');

            return ['failed_24h' => $n];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function admins()
    {
        try {
            $n = (int) Db::getInstance(_PS_USE_SQL_SLAVE_)->getValue('SELECT COUNT(*) FROM `' . _DB_PREFIX_ . 'employee` WHERE active = 1 AND id_profile = ' . (int) _PS_ADMIN_PROFILE_);

            return ['n' => $n];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function home($url)
    {
        $out = ['code' => 0, 'text_n' => 0, 'error' => ''];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_USERAGENT => 'Site Failure Alerts (self-check)',
        ]);
        $body = curl_exec($ch);
        if ($body === false) {
            $out['error'] = self::short(curl_error($ch));
        } else {
            $out['code'] = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $out['text_n'] = SfwRules::visibleTextLength((string) $body);
        }
        curl_close($ch);

        return $out;
    }

    public static function short($m)
    {
        $m = (string) preg_replace('/\s+/', ' ', (string) $m);
        $m = (string) preg_replace('/\s*\(see https?:[^)]*\).*$/', '', $m);

        return substr(trim($m), 0, 160);
    }
}
