<?php
/**
 * Optional: let a cron job (or the "Cron tasks manager" module) run the checks.
 *   https://your-shop/modules/sitefailurealerts/cron.php?token=...
 *
 * @author    Agency Resource Keeper <support@ark-manager.com>
 * @copyright 2026 Agency Resource Keeper
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License version 3.0
 */
require_once dirname(__FILE__, 3) . '/config/config.inc.php';

$module = Module::getInstanceByName('sitefailurealerts');
$token = (string) Configuration::getGlobalValue('SFW_TOKEN');
if (!$module || !$module->active || $token === '' || !hash_equals($token, (string) Tools::getValue('token'))) {
    header('HTTP/1.1 403 Forbidden');
    exit('Forbidden');
}
$r = $module->run('cron');
header('Content-Type: text/plain; charset=utf-8');
echo empty($r['ran']) ? "busy\n" : (count($r['problems']) . " open\n");
