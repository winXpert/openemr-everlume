<?php

/**
 * interface/billing/customize_log.php - starting point for customization of billing log
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2014 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Core\OEGlobalsBag;

//ensure user has proper access
if (!AclMain::aclCheckCore('acct', 'eob', '', 'write') && !AclMain::aclCheckCore('acct', 'bill', '', 'write')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/eob or acct/bill: Billing Log", xl("Billing Log"));
}

$filename = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . '/documents/edi/process_bills.log';
$logText = '';

if (file_exists($filename)) {
    $fh = file_get_contents($filename);
    $cryptoGen = ServiceContainer::getCrypto();
    $logText = $cryptoGen->decryptFromFilesystem($fh);
}

$encounterInput = $_GET['encounter'] ?? null;
$encounter = is_scalar($encounterInput)
    ? filter_var((string)$encounterInput, FILTER_VALIDATE_INT)
    : false;
$encounterHistory = '';
if (is_int($encounter) && $encounter > 0) {
    $result = sqlStatement(
        'SELECT c.version, c.bill_process, c.bill_time, c.process_time, c.process_file,
                DATE(e.date) AS dos, ic.name AS payer_name,
                (SELECT MIN(DATE(b.date)) FROM billing AS b
                  WHERE b.pid = c.patient_id AND b.encounter = c.encounter_id) AS first_billing_date,
                (SELECT MAX(DATE(b.date)) FROM billing AS b
                  WHERE b.pid = c.patient_id AND b.encounter = c.encounter_id) AS last_billing_date
           FROM claims AS c
           LEFT JOIN form_encounter AS e
             ON e.pid = c.patient_id AND e.encounter = c.encounter_id
           LEFT JOIN insurance_companies AS ic ON ic.id = c.payer_id
          WHERE c.encounter_id = ?
          ORDER BY c.version',
        [$encounter]
    );
    $historyLines = [
        'Claim history from OpenEMR records — this is not confirmation of payer receipt.',
        'Encounter: #' . $encounter,
    ];
    $foundClaimHistory = false;
    while ($claim = sqlFetchArray($result)) {
        $foundClaimHistory = true;
        if (count($historyLines) === 2) {
            $historyLines[] = 'Date of service: ' . (string)($claim['dos'] ?? 'Not recorded');
            $historyLines[] = 'Payer: ' . (string)($claim['payer_name'] ?? 'Not recorded');
            $historyLines[] = 'Billing entry dates: '
                . (string)($claim['first_billing_date'] ?? 'Not recorded')
                . ' - '
                . (string)($claim['last_billing_date'] ?? 'Not recorded');
        }

        $billProcess = (int)($claim['bill_process'] ?? 0);
        $processTime = trim((string)($claim['process_time'] ?? ''));
        if ($billProcess === 2) {
            $processStatus = 'Billing process marked complete; process time: '
                . ($processTime !== '' ? $processTime : 'Not recorded');
        } elseif ($billProcess === 1) {
            $processStatus = 'Billing process in progress; transmission not confirmed';
        } else {
            $processStatus = 'Transmission not recorded (bill_process=' . $billProcess . ')';
        }
        $historyLines[] = 'Version ' . (string)$claim['version']
            . ' — claim version date: ' . (string)($claim['bill_time'] ?? 'Not recorded')
            . '; ' . $processStatus
            . '; process file/code: ' . (string)($claim['process_file'] ?: 'Not recorded');
    }

    if (!$foundClaimHistory) {
        $historyLines[] = 'No claim history records found for this encounter.';
    }
    $encounterHistory = implode("\n", $historyLines);
}

$displayText = $encounterHistory;
if ($logText !== '') {
    $displayText .= ($displayText !== '' ? "\n\n--- Saved Billing Process Log ---\n" : '') . $logText;
}

if ($displayText !== '') {
    echo nl2br(text($displayText));
} else {
    echo xlt("Billing log is empty");
}
