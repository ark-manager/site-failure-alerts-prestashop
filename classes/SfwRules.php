<?php
/**
 * Site Failure Alerts — the rules: plain thresholds the shop owner sets.
 * No learning, no scoring. Pure PHP (7.2+), proven without PrestaShop: tests/rules_test.php.
 *
 * @author    Agency Resource Keeper <support@ark-manager.com>
 * @copyright 2026 Agency Resource Keeper
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
if (!defined('_PS_VERSION_') && !defined('SFW_TEST')) {
    exit;
}

class SfwRules
{
    const CHECKS = ['orders', 'stuck', 'payment', 'forms', 'mail', 'home', 'admin'];

    const MIN_ACTIVITY_30D = 3;

    const BLANK_TEXT_CHARS = 50;

    public static function defaults()
    {
        return [
            'enabled' => array_fill_keys(self::CHECKS, true),
            'orders_hours' => 24,
            'stuck_days' => 3,
            'payment_errors_24h' => 3,
            'forms_hours' => 72,
            'mail_failed_min' => 1,
        ];
    }

    public static function normalise($in)
    {
        $d = self::defaults();
        $in = is_array($in) ? $in : [];
        $out = $d;
        $en = isset($in['enabled']) && is_array($in['enabled']) ? $in['enabled'] : $d['enabled'];
        foreach (self::CHECKS as $c) {
            $out['enabled'][$c] = array_key_exists($c, $en) ? (bool) $en[$c] : true;
        }
        $out['orders_hours'] = self::clamp(isset($in['orders_hours']) ? $in['orders_hours'] : $d['orders_hours'], 1, 720);
        $out['stuck_days'] = self::clamp(isset($in['stuck_days']) ? $in['stuck_days'] : $d['stuck_days'], 1, 60);
        $out['payment_errors_24h'] = self::clamp(isset($in['payment_errors_24h']) ? $in['payment_errors_24h'] : $d['payment_errors_24h'], 1, 10000);
        $out['forms_hours'] = self::clamp(isset($in['forms_hours']) ? $in['forms_hours'] : $d['forms_hours'], 1, 2160);
        $out['mail_failed_min'] = self::clamp(isset($in['mail_failed_min']) ? $in['mail_failed_min'] : $d['mail_failed_min'], 1, 100000);

        return $out;
    }

    /**
     * @return array ['problems' => [key => ['text' =>, 'event' =>]], 'state' => [...]]
     */
    public static function evaluate(array $r, array $s, array $state)
    {
        $on = $s['enabled'];
        $p = [];

        // 1. The shop stopped taking orders.
        $o = isset($r['orders']) ? $r['orders'] : null;
        if (!empty($on['orders']) && is_array($o) && $o['n_30d'] >= self::MIN_ACTIVITY_30D
            && $o['last_age_h'] !== null && $o['last_age_h'] >= $s['orders_hours']) {
            $p['orders'] = self::problem(sprintf('No new orders for %d hours. In the last 30 days this shop took %d orders: check the checkout and the payment modules.', $o['last_age_h'], $o['n_30d']));
        }

        // 2. Paid orders left waiting.
        if (!empty($on['stuck']) && is_array($o) && $o['stuck'] >= 1) {
            $p['stuck'] = self::problem(sprintf('%d paid %s been waiting to be shipped for more than %d days.', $o['stuck'], $o['stuck'] === 1 ? 'order has' : 'orders have', $s['stuck_days']));
        }

        // 3. Payments failing.
        if (!empty($on['payment']) && is_array($o) && $o['payment_errors_24h'] >= $s['payment_errors_24h']) {
            $p['payment'] = self::problem(sprintf('%d orders ended in "Payment error" in the last 24 hours. A payment module may be broken.', $o['payment_errors_24h']));
        }

        // 4. The contact form went silent.
        $f = isset($r['forms']) ? $r['forms'] : null;
        if (!empty($on['forms']) && is_array($f) && $f['n_30d'] >= self::MIN_ACTIVITY_30D
            && $f['last_age_h'] !== null && $f['last_age_h'] >= $s['forms_hours']) {
            $p['forms'] = self::problem(sprintf('No contact form messages for %d hours. In the last 30 days customers sent %d: send a test message and check that it arrives.', $f['last_age_h'], $f['n_30d']));
        }

        // 5. E-mails failing.
        $m = isset($r['mail']) ? $r['mail'] : null;
        if (!empty($on['mail']) && is_array($m) && $m['failed_24h'] >= $s['mail_failed_min']) {
            $p['mail'] = self::problem(sprintf('%d %s from the shop failed to send in the last 24 hours. Order confirmations may not be reaching customers.', $m['failed_24h'], $m['failed_24h'] === 1 ? 'e-mail' : 'e-mails'));
        }

        // 6. The home page.
        $h = isset($r['home']) ? $r['home'] : null;
        if (!empty($on['home']) && is_array($h)) {
            if ($h['error'] !== '') {
                $p['home'] = self::problem(sprintf('The shop home page did not answer (%s).', $h['error']));
            } elseif ($h['code'] !== 200) {
                $p['home'] = self::problem(sprintf('The shop home page answered with error %d.', $h['code']));
            } elseif ($h['text_n'] < self::BLANK_TEXT_CHARS) {
                $p['home'] = self::problem('The shop home page opens but shows almost nothing (a blank page).');
            }
        }

        // 7. A new SuperAdmin employee. An event, told once.
        $a = isset($r['admins']) ? $r['admins'] : null;
        $prev = isset($state['admins_n']) ? (int) $state['admins_n'] : null;
        if (is_array($a)) {
            if (!empty($on['admin']) && $prev !== null && $a['n'] > $prev) {
                $p['admin'] = self::problem(sprintf('A new SuperAdmin employee appeared: there are now %d (there were %d). If nobody on your team created it, treat it as a break-in.', $a['n'], $prev), true);
            }
            $state['admins_n'] = $a['n'];
        }

        return ['problems' => $p, 'state' => $state];
    }

    public static function diff(array $problems, array $open, $now)
    {
        $new = [];
        $cleared = [];
        $next = [];
        foreach ($problems as $k => $pr) {
            if (!isset($open[$k])) {
                $new[$k] = $pr['text'];
            }
            if (!$pr['event']) {
                $next[$k] = isset($open[$k]) ? (int) $open[$k] : (int) $now;
            }
        }
        foreach ($open as $k => $since) {
            if (!isset($problems[$k])) {
                $cleared[] = (string) $k;
            }
        }

        return ['new' => $new, 'cleared' => $cleared, 'open' => $next];
    }

    public static function visibleTextLength($html)
    {
        $t = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', (string) $html);
        $t = strip_tags((string) $t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/\s+/u', ' ', $t);

        return function_exists('mb_strlen') ? mb_strlen(trim((string) $t)) : strlen(trim((string) $t));
    }

    private static function problem($text, $event = false)
    {
        return ['text' => $text, 'event' => $event];
    }

    private static function clamp($v, $lo, $hi)
    {
        $n = is_numeric($v) ? (int) $v : $lo;

        return max($lo, min($hi, $n));
    }
}
