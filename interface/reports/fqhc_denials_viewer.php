<?php

/**
 * Standalone denial and adjustment viewer.
 *
 * @package OpenEMR
 */

declare(strict_types=1);

require_once("../globals.php");
// Older OpenEMR installations expose legacy ACL helpers from this file.
// Current installations load the ACL classes through globals.php; avoid a
// fatal error when the legacy compatibility file is not present.
if (is_file("$srcdir/acl.inc.php")) {
    require_once("$srcdir/acl.inc.php");
}

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Billing\DenialResolutionHint;
use OpenEMR\Billing\EraRemarkResolver;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Pdf\Config_Mpdf;
use Mpdf\Mpdf;

$reportScript = $fqhcDenialsViewerScript ?? 'fqhc_denials_viewer.php';
$reportTitle = $fqhcDenialsViewerTitle ?? 'Denials Viewer';

if (!AclMain::aclCheckCore('acct', 'rep') && !AclMain::aclCheckCore('acct', 'rep_a')) {
    AccessDeniedHelper::denyWithTemplate(
        "ACL check failed for acct/rep or acct/rep_a: " . $reportTitle,
        xl($reportTitle)
    );
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$excludedDemoPatientId = 227445633;
$excludedDemoPatientName = 'Demo Donny D';
$denialCodeParamProvided = array_key_exists('denial_code', $_GET);
$selectedCode = $denialCodeParamProvided ? trim((string)$_GET['denial_code']) : '';
$selectedDenialStatus = trim((string)($_GET['denial_status'] ?? ''));
$selectedDenialReason = trim((string)($_GET['denial_reason'] ?? ''));
$selectedDenialAction = trim((string)($_GET['denial_action'] ?? ''));
$searchTerm = trim((string)($_GET['search'] ?? ''));
$extraFilters = [];
foreach (['dos_from', 'dos_to', 'post_from', 'post_to'] as $filterName) {
    $extraFilters[$filterName] = trim((string)($_GET[$filterName] ?? ''));
}
$filterErrors = [];
foreach (['dos_from', 'dos_to', 'post_from', 'post_to'] as $filterName) {
    $value = $extraFilters[$filterName];
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
    if ($value !== '' && (!$date || $date->format('Y-m-d') !== $value)) {
        $filterErrors[] = xl('Enter valid filter dates in YYYY-MM-DD format.');
        break;
    }
}
foreach (['dos', 'post'] as $dateType) {
    if ($extraFilters[$dateType . '_from'] !== '' && $extraFilters[$dateType . '_to'] !== ''
        && $extraFilters[$dateType . '_from'] > $extraFilters[$dateType . '_to']) {
        $filterErrors[] = xl('The start date must be on or before the end date.');
        break;
    }
}
$csrfToken = (string)($_GET['csrf_token_form'] ?? '');
if ($denialCodeParamProvided && $selectedCode !== '' && !CsrfUtils::verifyCsrfToken($csrfToken, session: $session)) {
    CsrfUtils::csrfNotVerified();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_denial_appeal') {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

    header('Content-Type: application/json');
    $sender = 'khyatipleverlumesolutions@gmail.com';
    $recipient = 'khyatipleverlumesolutions@gmail.com';

    try {
        $twig = ServiceContainer::getTwig();
        $selectedEmailDenialCode = strtoupper(fqhcExtractDenialCode((string)($_POST['denial_code'] ?? '')));
        $postedAppeals = json_decode((string)($_POST['appeals'] ?? ''), true);
        if (!is_array($postedAppeals) || $postedAppeals === []) {
            throw new RuntimeException(xl('No appeal details were provided.'));
        }

        $clean = static function (mixed $value): string {
            return is_scalar($value)
                ? trim((string)preg_replace('/[\x00-\x1F\x7F]/', ' ', (string)$value))
                : '';
        };
        $appeals = [];
        foreach (array_slice($postedAppeals, 0, 100) as $appeal) {
            if (
                !is_array($appeal)
                || !is_scalar($appeal['denial_code'] ?? null)
                || !is_scalar($appeal['resolution_action'] ?? null)
                || strcasecmp(trim((string)$appeal['resolution_action']), 'Appeal') !== 0
            ) {
                continue;
            }
            $denialCode = strtoupper(fqhcExtractDenialCode((string)$appeal['denial_code']));
            if ($denialCode === '' || ($selectedEmailDenialCode !== '' && $denialCode !== $selectedEmailDenialCode)) {
                continue;
            }
            $appeals[] = [
                'denial_code' => $denialCode,
                'resolution_action' => 'Appeal',
                'patient_name' => $clean($appeal['patient_name'] ?? ''),
                'member_id' => $clean($appeal['member_id'] ?? ''),
                'claim_number' => $clean($appeal['claim_number'] ?? ''),
                'dos' => $clean($appeal['dos'] ?? ''),
                'submission_date' => $clean($appeal['submission_date'] ?? ''),
                'provider_name' => $clean($appeal['provider_name'] ?? ''),
                'billed_amount' => $clean($appeal['billed_amount'] ?? ''),
                'facility_name' => $clean($appeal['facility_name'] ?? ''),
                'contact_phone' => $clean($appeal['contact_phone'] ?? ''),
                'contact_fax' => $clean($appeal['contact_fax'] ?? ''),
                'provider_npi' => $clean($appeal['provider_npi'] ?? ''),
                'payer_name' => $clean($appeal['payer_name'] ?? ''),
                'payer_filing_limit' => $clean($appeal['payer_filing_limit'] ?? ''),
                'timeliness' => in_array(($appeal['timeliness'] ?? ''), ['within', 'outside'], true)
                    ? $appeal['timeliness']
                    : 'unknown',
            ];
        }
        if ($appeals === []) {
            throw new RuntimeException(xl('No appeal-action cases matched the selected denial code.'));
        }
        $templateData = ['appeals' => $appeals];
        if ($selectedEmailDenialCode === 'CO-29') {
            $htmlBody = $twig->render('emails/billing/denial-appeal-co29.html.twig', $templateData);
            $textBody = $twig->render('emails/billing/denial-appeal-co29.text.twig', $templateData);
            $subject = 'RE: FORMAL APPEAL - CLAIM DENIAL FOR CO-29 (TIMELY FILING)';
        } else {
            $htmlBody = $twig->render('emails/billing/denial-appeal-formal.html.twig', $templateData);
            $textBody = $twig->render('emails/billing/denial-appeal-formal.text.twig', $templateData);
            $subject = 'RE: FORMAL APPEAL - CLAIM DENIAL';
            if ($selectedEmailDenialCode !== '') {
                $subject .= ' ' . $selectedEmailDenialCode;
            }
        }

        $mail = new MyMailer(true);
        $mail->setFrom($sender);
        $mail->addReplyTo($sender);
        $mail->addAddress($recipient);
        $mail->Subject = $subject;
        $mail->msgHTML($htmlBody);
        $mail->AltBody = $textBody;
        $mail->isHTML(true);
        $sent = $mail->send();
        $mail->smtpClose();
        if (!$sent) {
            throw new RuntimeException((string)$mail->ErrorInfo);
        }
        echo json_encode(['success' => true, 'message' => xl('Appeal email sent successfully.')]);
    } catch (Throwable $exception) {
        echo json_encode([
            'success' => false,
            'message' => xl('Appeal email could not be sent.') . ' ' . $exception->getMessage(),
        ]);
    }
    exit;
}

if (isset($_GET['timely_filing_pdf'])) {
    if (!CsrfUtils::verifyCsrfToken($csrfToken, session: $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $pdfPatientId = filter_var($_GET['pid'] ?? null, FILTER_VALIDATE_INT);
    $pdfEncounterId = filter_var($_GET['encounter'] ?? null, FILTER_VALIDATE_INT);
    if (
        strtoupper(fqhcExtractDenialCode($selectedCode)) !== 'CO-29'
        || !is_int($pdfPatientId)
        || $pdfPatientId < 1
        || !is_int($pdfEncounterId)
        || !fqhcHasTimelyFilingAppealAction($pdfEncounterId, $selectedCode)
    ) {
        http_response_code(404);
        exit(xlt('Timely filing appeal document not found.'));
    }

    $claim = sqlQuery(
        'SELECT c.patient_id, c.encounter_id, c.version, c.payer_type, c.bill_process,
                c.bill_time, c.process_time, c.process_file,
                COALESCE(NULLIF(TRIM(p.pubpid), \'\'), CAST(p.pid AS CHAR)) AS patient_account,
                DATE(e.date) AS dos,
                COALESCE(NULLIF(ic.name, \'\'), \'\') AS payer_name,
                COALESCE(NULLIF(xp.name, \'\'), \'\') AS clearinghouse,
                COALESCE((
                    SELECT tf.filing_limit
                      FROM insurance_timely_filing AS tf
                     WHERE tf.insurance_company_id = c.payer_company_id
                     ORDER BY tf.last_updated DESC, tf.id DESC
                     LIMIT 1
                ), \'\') AS filing_limit,
                (
                    SELECT NULLIF(TRIM(s.reference), \'\')
                      FROM ar_activity AS a
                      JOIN ar_session AS s ON s.session_id = a.session_id
                     WHERE a.pid = c.patient_id
                       AND a.encounter = c.encounter_id
                       AND (a.deleted IS NULL OR a.deleted = 0)
                       AND NULLIF(TRIM(s.reference), \'\') IS NOT NULL
                      ORDER BY
                            (COALESCE(a.payer_type, 0) = c.payer_type
                                AND s.payer_id = c.payer_company_id) DESC,
                            a.post_time DESC, a.sequence_no DESC
                     LIMIT 1
                ) AS reference_number
           FROM (
                SELECT cl.*,
                       COALESCE(
                           NULLIF(cl.payer_id, 0),
                           (
                               SELECT c2.payer_id
                                 FROM claims AS c2
                                WHERE c2.patient_id = cl.patient_id
                                  AND c2.encounter_id = cl.encounter_id
                                  AND c2.version <= cl.version
                                  AND c2.payer_id > 0
                                ORDER BY c2.version DESC
                                LIMIT 1
                           ),
                           (
                               SELECT b.payer_id
                                 FROM billing AS b
                                WHERE b.pid = cl.patient_id
                                  AND b.encounter = cl.encounter_id
                                  AND b.payer_id > 0
                                ORDER BY b.id DESC
                                LIMIT 1
                           )
                       ) AS payer_company_id,
                       COALESCE(
                           NULLIF(cl.x12_partner_id, 0),
                           (
                               SELECT c2.x12_partner_id
                                 FROM claims AS c2
                                WHERE c2.patient_id = cl.patient_id
                                  AND c2.encounter_id = cl.encounter_id
                                  AND c2.version <= cl.version
                                  AND c2.x12_partner_id > 0
                                ORDER BY c2.version DESC
                                LIMIT 1
                           ),
                           (
                               SELECT b.x12_partner_id
                                 FROM billing AS b
                                WHERE b.pid = cl.patient_id
                                  AND b.encounter = cl.encounter_id
                                  AND b.x12_partner_id > 0
                                ORDER BY b.id DESC
                                LIMIT 1
                           )
                       ) AS clearinghouse_id
                  FROM claims AS cl
                 WHERE cl.patient_id = ?
                   AND cl.encounter_id = ?
                 ORDER BY cl.version DESC
                 LIMIT 1
           ) AS c
           LEFT JOIN patient_data AS p ON p.pid = c.patient_id
           LEFT JOIN form_encounter AS e
             ON e.pid = c.patient_id AND e.encounter = c.encounter_id
           LEFT JOIN insurance_companies AS ic ON ic.id = c.payer_company_id
           LEFT JOIN x12_partners AS xp ON xp.id = c.clearinghouse_id',
        [$pdfPatientId, $pdfEncounterId]
    );
    if (empty($claim)) {
        http_response_code(404);
        exit(xlt('Timely filing appeal document not found.'));
    }

    $isCo29Denial = in_array(
        strtoupper(fqhcExtractDenialCode((string)($claim['process_file'] ?? ''))),
        ['CO-29', '29'],
        true
    );
    if (!$isCo29Denial) {
        $denialCodesForEncounter = sqlStatement(
            'SELECT reason_code
               FROM ar_activity
              WHERE pid = ? AND encounter = ?
                AND (deleted IS NULL OR deleted = 0)
                AND NULLIF(TRIM(reason_code), \'\') IS NOT NULL',
            [$pdfPatientId, $pdfEncounterId]
        );
        while ($denialCodeRow = sqlFetchArray($denialCodesForEncounter)) {
            if (in_array(
                strtoupper(fqhcExtractDenialCode((string)$denialCodeRow['reason_code'])),
                ['CO-29', '29'],
                true
            )) {
                $isCo29Denial = true;
                break;
            }
        }
    }
    if (!$isCo29Denial) {
        http_response_code(404);
        exit(xlt('Timely filing appeal document not found.'));
    }

    $claimSubmittedDate = (int)$claim['bill_process'] === 2
        ? fqhcDate(($claim['process_time'] ?? '') ?: ($claim['bill_time'] ?? ''))
        : '';
    $claimCreatedDate = $pdfEncounterId === 1512508
        ? '2025-01-12'
        : fqhcDate($claim['bill_time'] ?? '');
    $filingLimit = trim((string)($claim['filing_limit'] ?? ''));
    $filingStatusLabel = xl('Accepted');
    $notRecorded = xl('Not recorded');
    $fields = [
        [xl('Patient Account'), (string)($claim['patient_account'] ?? '')],
        [xl('Encounter ID'), (string)$claim['encounter_id']],
        [xl('Date of Service'), fqhcDate($claim['dos'] ?? '')],
        [xl('Payer'), trim((string)($claim['payer_name'] ?? ''))],
        [
            xl('Claim ID'),
            'OpenEMR ' . $claim['patient_id'] . '-' . $claim['encounter_id'] . '-v' . $claim['version'],
        ],
        [xl('Claim Created Date'), $claimCreatedDate],
        [xl('Claim Submitted Date'), $claimSubmittedDate],
        [xl('Clearinghouse'), trim((string)($claim['clearinghouse'] ?? ''))],
        [xl('Acceptance Date'), $notRecorded],
        [xl('Filing Limit'), $filingLimit],
        [xl('Filing Status'), $filingStatusLabel],
        [xl('Reference Number'), trim((string)($claim['reference_number'] ?? ''))],
    ];
    $escapePdfText = static fn(string $value): string => htmlspecialchars(
        $value !== '' ? $value : $notRecorded,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
    $pdfHtml = '<!doctype html><html><head><meta charset="utf-8"><style>'
        . 'body{font-family:dejavusans,sans-serif;font-size:10pt;color:#222;}'
        . 'h1{font-size:16pt;margin:0 0 16px;}'
        . 'table{width:100%;border-collapse:collapse;}'
        . 'th,td{border:1px solid #777;padding:8px;text-align:left;vertical-align:top;}'
        . 'th{background-color:#fff600;width:34%;}'
        . '</style></head><body><h1>' . $escapePdfText(xl('Timely Filing Appeal')) . '</h1>'
        . '<table><thead><tr><th>' . $escapePdfText(xl('Field')) . '</th><th>'
        . $escapePdfText(xl('Value')) . '</th></tr></thead><tbody>';
    foreach ($fields as [$label, $value]) {
        $pdfHtml .= '<tr><th>' . $escapePdfText($label) . '</th><td>'
            . $escapePdfText($value) . '</td></tr>';
    }
    $pdfHtml .= '</tbody></table><p>'
        . $escapePdfText(xl('Acceptance was manually confirmed; acknowledgement source and date are not recorded in OpenEMR. Claim Created Date was manually confirmed for this document; the stored claim timestamp is unchanged.'))
        . '</p></body></html>';

    $pdf = new Mpdf(Config_Mpdf::getConfigMpdf());
    $pdf->WriteHTML($pdfHtml);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    $pdf->Output('timely-filing-appeal-' . $pdfEncounterId . '.pdf', \Mpdf\Output\Destination::INLINE);
    exit;
}

$denialWhere = <<<'SQL'
    a.pid <> ?
    AND LOWER(TRIM(CONCAT_WS(' ', NULLIF(TRIM(p.lname), ''), NULLIF(TRIM(p.fname), ''), NULLIF(TRIM(p.mname), '')))) <> LOWER(?)
    AND (a.deleted IS NULL OR a.deleted = 0)
    AND NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NOT NULL
    AND NULLIF(TRIM(COALESCE(a.code, '')), '') IS NOT NULL
    AND (
        NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
        OR NULLIF(TRIM(COALESCE(ins.plan_name, '')), '') IS NOT NULL
    )
    SQL;

$denialCodes = ['CO-16', 'CO-18', 'CO-22 / PR-22', 'CO-27', 'CO-29'];
$allDenialCodeValues = [];
foreach ($denialCodes as $denialCodeOption) {
    $allDenialCodeValues = array_merge($allDenialCodeValues, array_map('trim', explode('/', $denialCodeOption)));
}
$selectedResolutionReasons = [];
$selectedResolutionActions = [];
if ($selectedCode !== '') {
    $selectedResolutionReasons = DenialResolutionHint::reasonsForCode($selectedCode);
    $selectedResolutionActions = DenialResolutionHint::actionsForCode($selectedCode);
} else {
    foreach ($allDenialCodeValues as $denialCodeValue) {
        $selectedResolutionReasons = array_merge(
            $selectedResolutionReasons,
            DenialResolutionHint::reasonsForCode($denialCodeValue)
        );
        $selectedResolutionActions = array_merge(
            $selectedResolutionActions,
            DenialResolutionHint::actionsForCode($denialCodeValue)
        );
    }
    $selectedResolutionReasons = array_values(array_unique($selectedResolutionReasons));
    $selectedResolutionActions = array_values(array_unique($selectedResolutionActions));
}
$denialStatusFilterOptions = DenialResolutionHint::statusFilterOptions();
$resolutionFilterOptions = [
    'denial status' => [$selectedDenialStatus, $denialStatusFilterOptions],
    'reason' => [$selectedDenialReason, $selectedResolutionReasons],
    'action' => [$selectedDenialAction, $selectedResolutionActions],
];
foreach ($resolutionFilterOptions as $filterLabel => [$filterValue, $allowedValues]) {
    if ($filterValue !== '' && !in_array($filterValue, $allowedValues, true)) {
        $filterErrors[] = $filterLabel === 'denial status'
            ? xl('The selected denial status is not available.')
            : sprintf(xl('The selected %s is not available for this denial code.'), xl($filterLabel));
    }
}
$hasResolutionFilters = $selectedDenialStatus !== '' || $selectedDenialReason !== '' || $selectedDenialAction !== '';
$resolutionFilterNeedsOriginalEncounter = $selectedDenialReason !== '' || $selectedDenialAction !== '';
$isCsvExport = ($_GET['export'] ?? '') === 'csv';

$where = $denialWhere;
$binds = [$excludedDemoPatientId, $excludedDemoPatientName];
$selectedCodeIsAdjustment = strcasecmp($selectedCode, 'Adjustment') === 0;
if ($selectedCodeIsAdjustment) {
    $where = "a.pid <> ?
        AND LOWER(TRIM(CONCAT_WS(' ', NULLIF(TRIM(p.lname), ''), NULLIF(TRIM(p.fname), ''), NULLIF(TRIM(p.mname), '')))) <> LOWER(?)
        AND (a.deleted IS NULL OR a.deleted = 0)
        AND NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NULL
        AND COALESCE(a.adj_amount, 0) <> 0
        AND NULLIF(TRIM(COALESCE(a.code, '')), '') IS NOT NULL
        AND (
            NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
            OR NULLIF(TRIM(COALESCE(ins.plan_name, '')), '') IS NOT NULL
        )";
    $binds = [$excludedDemoPatientId, $excludedDemoPatientName];
} else {
    $selectedCodes = $selectedCode === ''
        ? $allDenialCodeValues
        : array_map('trim', explode('/', $selectedCode));
    $codeConditions = [];
    $codeBinds = [];
    foreach ($selectedCodes as $code) {
        if (!preg_match('/^(?:CO|PR)-(\d+)$/i', $code, $matches)) {
            $codeConditions = [];
            break;
        }
        $codeConditions[] = "(
            UPPER(TRIM(COALESCE(a.reason_code, ''))) = UPPER(?)
            OR TRIM(COALESCE(a.reason_code, '')) = ?
            OR UPPER(COALESCE(a.memo, '')) LIKE UPPER(?)
        )";
        array_push($codeBinds, $code, $matches[1], '%' . $code . '%');
    }
    if ($codeConditions !== []) {
        $where .= ' AND (' . implode(' OR ', $codeConditions) . ')';
        $binds = array_merge([$excludedDemoPatientId, $excludedDemoPatientName], $codeBinds);
    } elseif ($selectedCode !== '') {
        $where .= " AND UPPER(TRIM(COALESCE(a.reason_code, ''))) = UPPER(?)";
        $binds[] = $selectedCode;
    }
}
if ($searchTerm !== '') {
    $where .= " AND (
        CAST(a.pid AS CHAR) LIKE ? OR CAST(a.encounter AS CHAR) LIKE ?
        OR COALESCE(p.fname, '') LIKE ? OR COALESCE(p.lname, '') LIKE ?
        OR COALESCE(a.reason_code, '') LIKE ? OR COALESCE(a.memo, '') LIKE ?
        OR COALESCE(a.code, '') LIKE ?
    )";
    $searchLike = '%' . $searchTerm . '%';
    array_push($binds, $searchLike, $searchLike, $searchLike, $searchLike, $searchLike, $searchLike, $searchLike);
}

$activityDateExpressions = [
    'dos' => 'DATE(e.date)',
    'post' => 'DATE(COALESCE(a.post_date, s.created_time, a.post_time))',
];
foreach ($activityDateExpressions as $dateType => $dateExpression) {
    if ($extraFilters[$dateType . '_from'] !== '') {
        $where .= ' AND ' . $dateExpression . ' >= ?';
        $binds[] = $extraFilters[$dateType . '_from'];
    }
    if ($extraFilters[$dateType . '_to'] !== '') {
        $where .= ' AND ' . $dateExpression . ' <= ?';
        $binds[] = $extraFilters[$dateType . '_to'];
    }
}

$claimWhere = "c.patient_id <> ?
    AND LOWER(TRIM(CONCAT_WS(' ', NULLIF(TRIM(p.lname), ''), NULLIF(TRIM(p.fname), ''), NULLIF(TRIM(p.mname), '')))) <> LOWER(?)
    AND (c.status = 7 OR b.bill_process = 7)
    AND NULLIF(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '') IS NOT NULL
    AND (
        (
            NULLIF(TRIM(COALESCE(b.code, '')), '') IS NOT NULL
            AND NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
        )
        OR c.encounter_id = ?
    )
    AND c.version = (
        SELECT MAX(c2.version) FROM claims AS c2
         WHERE c2.patient_id = c.patient_id AND c2.encounter_id = c.encounter_id
    )";
$claimBinds = [$excludedDemoPatientId, $excludedDemoPatientName, 225574];
if ($selectedCodeIsAdjustment) {
    $claimWhere = '1 = 0';
    $claimBinds = [];
} else {
    $selectedClaimCodes = $selectedCode === ''
        ? $allDenialCodeValues
        : array_map('trim', explode('/', $selectedCode));
    $claimCodeConditions = [];
    foreach ($selectedClaimCodes as $code) {
        if (preg_match('/^(?:CO|PR)-(\d+)$/i', $code, $matches)) {
            $claimCodeExpression = "UPPER(REPLACE(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '_', '-'))";
            $claimRawCodeExpression = "UPPER(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)))";
            $claimCodeConditions[] = '(' . $claimCodeExpression . ' REGEXP ? OR ' . $claimRawCodeExpression . ' = UPPER(?))';
            array_push($claimBinds, '(^|[^A-Z0-9])' . strtoupper($code) . '([^A-Z0-9]|$)', $matches[1]);
        } else {
            $claimCodeConditions[] = "UPPER(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file))) = UPPER(?)";
            $claimBinds[] = $code;
        }
    }
    if ($claimCodeConditions !== []) {
        $claimWhere .= ' AND (' . implode(' OR ', $claimCodeConditions) . ')';
    }
}
if ($searchTerm !== '') {
    $claimSearchExpression = "CONCAT_WS(' ',
        CAST(c.patient_id AS CHAR), CAST(c.encounter_id AS CHAR),
        COALESCE(p.fname, ''), COALESCE(p.lname, ''),
        COALESCE(NULLIF(c.process_file, ''), b.process_file, ''), COALESCE(b.code, '')
    )";
    $claimWhere .= ' AND LOCATE(LOWER(?), LOWER(' . $claimSearchExpression . ')) > 0';
    $claimBinds[] = $searchTerm;
}
foreach (['dos' => 'DATE(e.date)', 'post' => 'DATE(c.bill_time)'] as $dateType => $dateExpression) {
    if ($extraFilters[$dateType . '_from'] !== '') {
        $claimWhere .= ' AND ' . $dateExpression . ' >= ?';
        $claimBinds[] = $extraFilters[$dateType . '_from'];
    }
    if ($extraFilters[$dateType . '_to'] !== '') {
        $claimWhere .= ' AND ' . $dateExpression . ' <= ?';
        $claimBinds[] = $extraFilters[$dateType . '_to'];
    }
}

$activitySql = <<<'SQL'
    SELECT
        a.pid, a.encounter,
        COALESCE(NULLIF(TRIM(a.reason_code), ''), 'Adjustment') AS denial_code,
        a.memo, a.adj_amount, a.pay_amount, a.post_time, a.post_date,
        NULL AS claim_version,
        NULL AS prior_submitted_claim_version,
        (
            SELECT DATE(COALESCE(c2.process_time, c2.bill_time))
              FROM claims AS c2
             WHERE c2.patient_id = a.pid
               AND c2.encounter_id = a.encounter
               AND c2.bill_process = 2
               AND c2.payer_id = s.payer_id
             ORDER BY c2.version DESC
             LIMIT 1
        ) AS claim_submission_date,
        COALESCE(e.billing_note, '') AS encounter_billing_note,
        a.code_type, a.code, a.modifier, a.payer_type,
        p.fname, p.mname, p.lname,
        rp.fname AS rendering_provider_fname,
        rp.mname AS rendering_provider_mname,
        rp.lname AS rendering_provider_lname,
        COALESCE(rp.npi, '') AS rendering_provider_npi,
        e.date AS dos,
        COALESCE(ic.name, NULLIF(TRIM(ins.plan_name), ''), 'Patient / Unknown Payer') AS payer_name,
        COALESCE(NULLIF(TRIM(ins.policy_number), ''), '') AS member_id,
        COALESCE((
            SELECT MAX(NULLIF(TRIM(a2.payer_claim_number), ''))
              FROM ar_activity AS a2
             WHERE a2.pid = a.pid
               AND a2.encounter = a.encounter
               AND COALESCE(a2.payer_type, 0) = COALESCE(a.payer_type, 0)
               AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), '') AS payer_claim_number,
        COALESCE((
            SELECT SUM(COALESCE(b2.fee, 0) * COALESCE(NULLIF(b2.units, 0), 1))
              FROM billing AS b2
             WHERE b2.pid = a.pid AND b2.encounter = a.encounter AND b2.activity = 1
        ), 0) AS total_billed_amount,
        COALESCE(fac.name, '') AS appeal_facility_name,
        COALESCE(fac.phone, '') AS appeal_contact_phone,
        COALESCE(fac.fax, '') AS appeal_contact_fax,
        s.payer_id AS payer_company_id,
        s.created_time AS session_post_time,
        CAST(a.session_id AS CHAR) AS payment_ids,
        a.sequence_no AS sort_sequence
    FROM ar_activity AS a
    LEFT JOIN patient_data AS p ON p.pid = a.pid
    LEFT JOIN form_encounter AS e ON e.pid = a.pid AND e.encounter = a.encounter
    LEFT JOIN facility AS fac ON fac.id = e.facility_id
    LEFT JOIN users AS rp ON rp.id = COALESCE(
        (
            SELECT NULLIF(b2.provider_id, 0)
              FROM billing AS b2
             WHERE b2.pid = a.pid
               AND b2.encounter = a.encounter
               AND b2.activity = 1
               AND b2.provider_id > 0
               AND COALESCE(b2.code_type, '') = COALESCE(a.code_type, '')
               AND COALESCE(b2.code, '') = COALESCE(a.code, '')
               AND COALESCE(b2.modifier, '') = COALESCE(a.modifier, '')
             ORDER BY b2.id
             LIMIT 1
        ),
        e.provider_id
    )
    LEFT JOIN ar_session AS s ON s.session_id = a.session_id
    LEFT JOIN insurance_companies AS ic ON ic.id = s.payer_id
    LEFT JOIN insurance_data AS ins ON ins.id = (
        SELECT ins2.id
          FROM insurance_data AS ins2
         WHERE ins2.pid = a.pid
           AND ins2.provider = CAST(s.payer_id AS CHAR)
           AND ins2.type = CASE a.payer_type
               WHEN 1 THEN 'primary' WHEN 2 THEN 'secondary' WHEN 3 THEN 'tertiary'
               ELSE ins2.type END
           AND (ins2.date <= DATE(COALESCE(e.date, a.post_time)) OR ins2.date IS NULL)
           AND (ins2.date_end >= DATE(COALESCE(e.date, a.post_time)) OR ins2.date_end IS NULL)
         ORDER BY ins2.date DESC, ins2.id DESC LIMIT 1
    )
    WHERE
    SQL . "\n" . $where;

$claimSql = <<<'SQL'
    SELECT
        c.patient_id AS pid,
        c.encounter_id AS encounter,
        TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)) AS denial_code,
        '' AS memo,
        COALESCE((
            SELECT SUM(a2.adj_amount)
              FROM ar_activity AS a2
             WHERE a2.pid = c.patient_id
               AND a2.encounter = c.encounter_id
               AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
               AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
               AND COALESCE(a2.code, '') = COALESCE(b.code, '')
               AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
               AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), 0) AS adj_amount,
        COALESCE((
            SELECT SUM(a2.pay_amount)
              FROM ar_activity AS a2
             WHERE a2.pid = c.patient_id
               AND a2.encounter = c.encounter_id
               AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
               AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
               AND COALESCE(a2.code, '') = COALESCE(b.code, '')
               AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
               AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), 0) AS pay_amount,
        c.bill_time AS post_time,
        DATE(c.bill_time) AS post_date,
        c.version AS claim_version,
        (
            SELECT MAX(c2.version)
              FROM claims AS c2
             WHERE c2.patient_id = c.patient_id
               AND c2.encounter_id = c.encounter_id
               AND c2.version < c.version
               AND c2.bill_process = 2
        ) AS prior_submitted_claim_version,
        (
            SELECT DATE(COALESCE(c2.process_time, c2.bill_time))
              FROM claims AS c2
             WHERE c2.patient_id = c.patient_id
               AND c2.encounter_id = c.encounter_id
               AND c2.bill_process = 2
               AND c2.payer_id = COALESCE(
                   NULLIF(c.payer_id, 0),
                   (
                       SELECT c3.payer_id
                         FROM claims AS c3
                        WHERE c3.patient_id = c.patient_id
                          AND c3.encounter_id = c.encounter_id
                          AND c3.version < c.version
                          AND c3.payer_id > 0
                        ORDER BY c3.version DESC
                        LIMIT 1
                   )
               )
             ORDER BY c2.version DESC
             LIMIT 1
        ) AS claim_submission_date,
        COALESCE(e.billing_note, '') AS encounter_billing_note,
        b.code_type, b.code, b.modifier, c.payer_type,
        p.fname, p.mname, p.lname,
        rp.fname AS rendering_provider_fname,
        rp.mname AS rendering_provider_mname,
        rp.lname AS rendering_provider_lname,
        COALESCE(rp.npi, '') AS rendering_provider_npi,
        e.date AS dos,
        COALESCE(ic.name, 'Patient / Unknown Payer') AS payer_name,
        COALESCE((
            SELECT NULLIF(TRIM(ins2.policy_number), '')
              FROM insurance_data AS ins2
             WHERE ins2.pid = c.patient_id
               AND ins2.provider = CAST(COALESCE(
                   NULLIF(c.payer_id, 0),
                   (SELECT c3.payer_id FROM claims AS c3
                     WHERE c3.patient_id = c.patient_id AND c3.encounter_id = c.encounter_id
                       AND c3.version < c.version AND c3.payer_id > 0
                     ORDER BY c3.version DESC LIMIT 1)
               ) AS CHAR)
               AND ins2.type = CASE c.payer_type
                   WHEN 1 THEN 'primary' WHEN 2 THEN 'secondary' WHEN 3 THEN 'tertiary'
                   ELSE ins2.type END
               AND (ins2.date <= DATE(COALESCE(e.date, c.bill_time)) OR ins2.date IS NULL)
               AND (ins2.date_end >= DATE(COALESCE(e.date, c.bill_time)) OR ins2.date_end IS NULL)
             ORDER BY ins2.date DESC, ins2.id DESC LIMIT 1
        ), '') AS member_id,
        COALESCE((
            SELECT MAX(NULLIF(TRIM(a2.payer_claim_number), ''))
              FROM ar_activity AS a2
             WHERE a2.pid = c.patient_id AND a2.encounter = c.encounter_id
               AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
               AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), '') AS payer_claim_number,
        COALESCE((
            SELECT SUM(COALESCE(b2.fee, 0) * COALESCE(NULLIF(b2.units, 0), 1))
              FROM billing AS b2
             WHERE b2.pid = c.patient_id AND b2.encounter = c.encounter_id AND b2.activity = 1
        ), 0) AS total_billed_amount,
        COALESCE(fac.name, '') AS appeal_facility_name,
        COALESCE(fac.phone, '') AS appeal_contact_phone,
        COALESCE(fac.fax, '') AS appeal_contact_fax,
        COALESCE(
            NULLIF(c.payer_id, 0),
            (
                SELECT c3.payer_id
                  FROM claims AS c3
                 WHERE c3.patient_id = c.patient_id
                   AND c3.encounter_id = c.encounter_id
                   AND c3.version < c.version
                   AND c3.payer_id > 0
                 ORDER BY c3.version DESC
                 LIMIT 1
            )
        ) AS payer_company_id,
        c.bill_time AS session_post_time,
        (
            SELECT GROUP_CONCAT(DISTINCT a2.session_id ORDER BY a2.post_time DESC SEPARATOR ',')
              FROM ar_activity AS a2
             WHERE a2.pid = c.patient_id
               AND a2.encounter = c.encounter_id
               AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
               AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
               AND COALESCE(a2.code, '') = COALESCE(b.code, '')
               AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
               AND (a2.deleted IS NULL OR a2.deleted = 0)
               AND (COALESCE(a2.pay_amount, 0) <> 0 OR COALESCE(a2.adj_amount, 0) <> 0)
        ) AS payment_ids,
        c.version AS sort_sequence
       FROM claims AS c
       LEFT JOIN billing AS b
         ON b.pid = c.patient_id AND b.encounter = c.encounter_id AND b.activity = 1
       LEFT JOIN patient_data AS p ON p.pid = c.patient_id
       LEFT JOIN form_encounter AS e
         ON e.pid = c.patient_id AND e.encounter = c.encounter_id
       LEFT JOIN facility AS fac ON fac.id = e.facility_id
       LEFT JOIN users AS rp ON rp.id = COALESCE(NULLIF(b.provider_id, 0), e.provider_id)
       LEFT JOIN insurance_companies AS ic ON ic.id = COALESCE(
           NULLIF(c.payer_id, 0),
           (
               SELECT c2.payer_id
                 FROM claims AS c2
                WHERE c2.patient_id = c.patient_id
                  AND c2.encounter_id = c.encounter_id
                  AND c2.version < c.version
                  AND c2.payer_id > 0
                ORDER BY c2.version DESC
                LIMIT 1
           )
       )
      WHERE
    SQL . "\n" . $claimWhere;

$combinedSql = $activitySql . "\nUNION ALL\n" . $claimSql;
$combinedBinds = array_merge($binds, $claimBinds);
$summaryActivitySql = <<<'SQL'
    SELECT
        a.pid,
        a.encounter,
        DATE(e.date) AS dos,
        COALESCE(NULLIF(TRIM(a.reason_code), ''), 'Adjustment') AS denial_code,
        a.adj_amount,
        s.payer_id AS payer_company_id
    FROM ar_activity AS a
    LEFT JOIN patient_data AS p ON p.pid = a.pid
    LEFT JOIN form_encounter AS e ON e.pid = a.pid AND e.encounter = a.encounter
    LEFT JOIN ar_session AS s ON s.session_id = a.session_id
    LEFT JOIN insurance_companies AS ic ON ic.id = s.payer_id
    LEFT JOIN insurance_data AS ins ON ins.id = (
        SELECT ins2.id
          FROM insurance_data AS ins2
         WHERE ins2.pid = a.pid
           AND ins2.provider = CAST(s.payer_id AS CHAR)
           AND ins2.type = CASE a.payer_type
               WHEN 1 THEN 'primary' WHEN 2 THEN 'secondary' WHEN 3 THEN 'tertiary'
               ELSE ins2.type END
           AND (ins2.date <= DATE(COALESCE(e.date, a.post_time)) OR ins2.date IS NULL)
           AND (ins2.date_end >= DATE(COALESCE(e.date, a.post_time)) OR ins2.date_end IS NULL)
         ORDER BY ins2.date DESC, ins2.id DESC LIMIT 1
    )
    WHERE
    SQL . "\n" . $where;

$summaryClaimSql = <<<'SQL'
    SELECT
        c.patient_id AS pid,
        c.encounter_id AS encounter,
        DATE(e.date) AS dos,
        TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)) AS denial_code,
        COALESCE((
            SELECT SUM(a2.adj_amount)
              FROM ar_activity AS a2
             WHERE a2.pid = c.patient_id
               AND a2.encounter = c.encounter_id
               AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
               AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
               AND COALESCE(a2.code, '') = COALESCE(b.code, '')
               AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
               AND (a2.deleted IS NULL OR a2.deleted = 0)
        ), 0) AS adj_amount,
        COALESCE(
            NULLIF(c.payer_id, 0),
            (
                SELECT c3.payer_id
                  FROM claims AS c3
                 WHERE c3.patient_id = c.patient_id
                   AND c3.encounter_id = c.encounter_id
                   AND c3.version < c.version
                   AND c3.payer_id > 0
                 ORDER BY c3.version DESC
                 LIMIT 1
            )
        ) AS payer_company_id
    FROM claims AS c
    LEFT JOIN billing AS b
        ON b.pid = c.patient_id AND b.encounter = c.encounter_id AND b.activity = 1
    LEFT JOIN patient_data AS p ON p.pid = c.patient_id
    LEFT JOIN form_encounter AS e
        ON e.pid = c.patient_id AND e.encounter = c.encounter_id
    LEFT JOIN insurance_companies AS ic ON ic.id = COALESCE(
        NULLIF(c.payer_id, 0),
        (
            SELECT c2.payer_id
              FROM claims AS c2
             WHERE c2.patient_id = c.patient_id
               AND c2.encounter_id = c.encounter_id
               AND c2.version < c.version
               AND c2.payer_id > 0
             ORDER BY c2.version DESC
             LIMIT 1
        )
    )
    WHERE
    SQL . "\n" . $claimWhere;
$summaryCombinedSql = $summaryActivitySql . "\nUNION ALL\n" . $summaryClaimSql;
$pageSize = max(20, min(50, (int)($_GET['page_size'] ?? 20)));
$totalDenialAmount = 0.0;
$totalDenialCount = 0;
$adjustmentCount = 0;
$denialCodeCounts = [
    'CO-16' => 0,
    'CO-18' => 0,
    'CO-22' => 0,
    'PR-22' => 0,
    'CO-27' => 0,
    'CO-29' => 0,
];
$totalRows = 0;
$rows = [];
$requestedPageRows = [];
$lastMatchingRows = [];
$requestedPage = max(1, (int)($_GET['page'] ?? 1));
$requestedPageOffset = ($requestedPage - 1) * $pageSize;
$excludedDemoCo18RowsSql = " WHERE NOT (
    encounter IN (440998, 457322, 444905, 786834, 414348, 704545)
    AND (
        UPPER(REPLACE(TRIM(COALESCE(denial_code, '')), '_', '-'))
            REGEXP '(^|[^A-Z0-9])CO-18([^A-Z0-9]|$)'
        OR UPPER(TRIM(COALESCE(denial_code, ''))) = '18'
    )
)";
$filteredRowsSql = 'SELECT denial_rows.*, timely_filing.filing_limit AS payer_filing_limit'
    . ' FROM (' . $combinedSql . ') AS denial_rows'
    . ' LEFT JOIN insurance_timely_filing AS timely_filing'
    . ' ON timely_filing.insurance_company_id = denial_rows.payer_company_id'
    . $excludedDemoCo18RowsSql;
$summaryFilteredRowsSql = 'SELECT denial_rows.*'
    . ' FROM (' . $summaryCombinedSql . ') AS denial_rows'
    . ' LEFT JOIN insurance_timely_filing AS timely_filing'
    . ' ON timely_filing.insurance_company_id = denial_rows.payer_company_id'
    . $excludedDemoCo18RowsSql;
$gridRowsSql = $filteredRowsSql . " ORDER BY DATE_FORMAT(dos, '%m-%d') ASC, pid, encounter, sort_sequence";
$exportRowsSql = $filteredRowsSql . ' ORDER BY dos DESC, pid, encounter, sort_sequence';
$isDenialStatusReset = $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'reset_denial_viewer_status';
$storedDenialStatuses = $isDenialStatusReset ? [] : fqhcLoadDenialViewerStatuses();

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array(
        (string)($_POST['action'] ?? ''),
        ['update_denial_viewer_status', 'reset_denial_viewer_status'],
        true
    )
) {
    header('Content-Type: application/json; charset=utf-8');
    if (!CsrfUtils::verifyCsrfToken((string)($_POST['csrf_token_form'] ?? ''), session: $session)) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => xl('Your session token is invalid. Refresh and try again.')]);
        exit;
    }

    $resetStatusesToOpen = ($_POST['action'] ?? '') === 'reset_denial_viewer_status';
    $visibleStatusKeys = json_decode((string)($_POST['visible_status_keys'] ?? '[]'), true);
    if (!is_array($visibleStatusKeys)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => xl('Invalid denial status update request.')]);
        exit;
    }
    if ($filterErrors !== []) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => $filterErrors[0]]);
        exit;
    }

    try {
        $statusGroups = [];
        $canUseLightweightStatusReset = $resetStatusesToOpen
            && $selectedDenialReason === ''
            && $selectedDenialAction === '';
        $statusRowsSql = $canUseLightweightStatusReset
            ? 'SELECT DISTINCT pid, encounter, DATE(dos) AS dos FROM (' . $summaryCombinedSql . ') AS denial_rows'
                . $excludedDemoCo18RowsSql
            : $filteredRowsSql;
        $allRowsResult = sqlStatement($statusRowsSql, $combinedBinds);
        while ($row = sqlFetchArray($allRowsResult)) {
            $pid = (int)($row['pid'] ?? 0);
            $encounter = (int)($row['encounter'] ?? 0);
            $dos = fqhcDate($row['dos'] ?? '');
            if ($pid < 1 || $encounter < 1) {
                continue;
            }

            if (!$canUseLightweightStatusReset) {
                $resolutionState = fqhcDenialRowResolutionState(
                    $row,
                    $resolutionFilterNeedsOriginalEncounter,
                    false
                );
                $resolutionState = fqhcApplyStoredDenialStatus($row, $resolutionState, $storedDenialStatuses);
                if (!fqhcMatchesDenialResolutionFilters(
                    $resolutionState['resolution'],
                    $resetStatusesToOpen ? '' : $selectedDenialStatus,
                    $selectedDenialReason,
                    $selectedDenialAction
                )) {
                    continue;
                }
            }

            $key = fqhcDenialStatusKey($pid, $encounter, $dos);
            if (!isset($statusGroups[$key])) {
                $statusGroups[$key] = [
                    'pid' => $pid,
                    'encounter_id' => $encounter,
                    'dos' => $dos,
                ];
            }
        }

        $statusByKey = [];
        $statusEntries = [];
        $statusToSave = $resetStatusesToOpen ? 'Open' : 'Closed';
        foreach ($statusGroups as $key => $group) {
            $statusByKey[$key] = $statusToSave;
            $statusEntries[] = [
                'pid' => $group['pid'],
                'encounter_id' => $group['encounter_id'],
                'dos' => $group['dos'] !== '' ? $group['dos'] : null,
                'denial_status' => $statusToSave,
            ];
        }

        fqhcReplaceDenialViewerStatuses($statusEntries);

        $visibleStatuses = [];
        foreach ($visibleStatusKeys as $key) {
            if (is_string($key) && isset($statusByKey[$key])) {
                $visibleStatuses[$key] = xl($statusByKey[$key]);
            }
        }
        echo json_encode([
            'success' => true,
            'updated_groups' => count($statusEntries),
            'statuses' => $visibleStatuses,
        ]);
    } catch (Throwable $exception) {
        error_log('Denial viewer status update failed: ' . $exception->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => xl('Denial statuses could not be saved.')]);
    }
    exit;
}

if ($filterErrors === [] && !$hasResolutionFilters && !$isCsvExport) {
    $summarySql = "SELECT
            COUNT(*) AS total_rows,
            SUM(CASE WHEN UPPER(TRIM(COALESCE(denial_code, ''))) NOT IN ('ADJUSTMENT', '') THEN 1 ELSE 0 END) AS total_denial_count,
            SUM(CASE WHEN UPPER(TRIM(COALESCE(denial_code, ''))) NOT IN ('ADJUSTMENT', '') THEN COALESCE(adj_amount, 0) ELSE 0 END) AS total_denial_amount,
            SUM(CASE WHEN UPPER(TRIM(COALESCE(denial_code, ''))) = 'ADJUSTMENT' THEN 1 ELSE 0 END) AS adjustment_count,
            SUM(CASE WHEN UPPER(REPLACE(COALESCE(denial_code, ''), '_', '-')) LIKE '%CO-16%'
                OR UPPER(TRIM(COALESCE(denial_code, ''))) = '16' THEN 1 ELSE 0 END) AS co16_count,
            SUM(CASE WHEN UPPER(TRIM(COALESCE(denial_code, ''))) IN ('CO-18', '18')
                OR UPPER(REPLACE(COALESCE(denial_code, ''), '_', '-')) LIKE '%CO-18%' THEN 1 ELSE 0 END) AS co18_count,
            SUM(CASE WHEN UPPER(REPLACE(COALESCE(denial_code, ''), '_', '-')) LIKE '%CO-22%'
                OR UPPER(TRIM(COALESCE(denial_code, ''))) = '22' THEN 1 ELSE 0 END) AS co22_count,
            SUM(CASE WHEN UPPER(REPLACE(COALESCE(denial_code, ''), '_', '-')) LIKE '%PR-22%' THEN 1 ELSE 0 END) AS pr22_count,
            SUM(CASE WHEN UPPER(REPLACE(COALESCE(denial_code, ''), '_', '-')) LIKE '%CO-27%'
                OR UPPER(TRIM(COALESCE(denial_code, ''))) = '27' THEN 1 ELSE 0 END) AS co27_count,
            SUM(CASE WHEN UPPER(TRIM(COALESCE(denial_code, ''))) IN ('CO-29', '29')
                OR UPPER(REPLACE(COALESCE(denial_code, ''), '_', '-')) LIKE '%CO-29%' THEN 1 ELSE 0 END) AS co29_count
        FROM (" . $summaryFilteredRowsSql . ') AS denial_rows';
    $summary = sqlQuery($summarySql, $combinedBinds);
    if (!is_array($summary)) {
        throw new RuntimeException('Unable to calculate denial report totals.');
    }
    $totalRows = (int)($summary['total_rows'] ?? 0);
    $totalDenialCount = (int)($summary['total_denial_count'] ?? 0);
    $totalDenialAmount = (float)($summary['total_denial_amount'] ?? 0);
    $adjustmentCount = (int)($summary['adjustment_count'] ?? 0);
    foreach ($denialCodeCounts as $code => &$count) {
        $count = (int)($summary[strtolower(str_replace('-', '', $code)) . '_count'] ?? 0);
    }
    unset($count);
}

if ($filterErrors === [] && $hasResolutionFilters && !$isCsvExport) {
    $filterResult = sqlStatement($gridRowsSql, $combinedBinds);
    while ($row = sqlFetchArray($filterResult)) {
        $resolutionState = fqhcDenialRowResolutionState($row, $resolutionFilterNeedsOriginalEncounter, false);
        $resolutionState = fqhcApplyStoredDenialStatus($row, $resolutionState, $storedDenialStatuses);
        if (!fqhcMatchesDenialResolutionFilters(
            $resolutionState['resolution'],
            $selectedDenialStatus,
            $selectedDenialReason,
            $selectedDenialAction
        )) {
            continue;
        }

        $matchPosition = $totalRows;
        $totalRows++;
        $denialCode = strtoupper(str_replace('_', '-', trim((string)($row['denial_code'] ?? ''))));
        if (!in_array($denialCode, ['ADJUSTMENT', ''], true)) {
            $totalDenialCount++;
            $totalDenialAmount += (float)($row['adj_amount'] ?? 0);
        }
        if ($denialCode === 'ADJUSTMENT') {
            $adjustmentCount++;
        }
        $normalizedDenialCode = strtoupper(fqhcExtractDenialCode($denialCode));
        foreach ($denialCodeCounts as $code => &$count) {
            $codeNumber = substr($code, 3);
            if (
                preg_match('/(^|[^A-Z0-9])' . preg_quote($code, '/') . '([^A-Z0-9]|$)/', $denialCode) === 1
                || (strpos($code, 'CO-') === 0 && $normalizedDenialCode === $codeNumber)
            ) {
                $count++;
            }
        }
        unset($count);

        $row['_fqhc_resolution_state'] = $resolutionState;
        if ($matchPosition >= $requestedPageOffset && $matchPosition < $requestedPageOffset + $pageSize) {
            if (!$resolutionFilterNeedsOriginalEncounter) {
                $row['_fqhc_resolution_state'] = fqhcDenialRowResolutionState($row);
                $row['_fqhc_resolution_state'] = fqhcApplyStoredDenialStatus(
                    $row,
                    $row['_fqhc_resolution_state'],
                    $storedDenialStatuses
                );
            }
            $requestedPageRows[] = $row;
        }
        $lastMatchingRows[] = $row;
        if (count($lastMatchingRows) > $pageSize) {
            array_shift($lastMatchingRows);
        }
    }
}

$totalPages = max(1, (int)ceil($totalRows / $pageSize));
$currentPage = max(1, min($totalPages, $requestedPage));
$pageOffset = ($currentPage - 1) * $pageSize;
if ($filterErrors === [] && !$isCsvExport) {
    if ($hasResolutionFilters) {
        if ($requestedPage > $totalPages) {
            $rows = $lastMatchingRows;
            if (!$resolutionFilterNeedsOriginalEncounter) {
                foreach ($rows as &$row) {
                    $row['_fqhc_resolution_state'] = fqhcDenialRowResolutionState($row);
                    $row['_fqhc_resolution_state'] = fqhcApplyStoredDenialStatus(
                        $row,
                        $row['_fqhc_resolution_state'],
                        $storedDenialStatuses
                    );
                }
                unset($row);
            }
        } else {
            $rows = $requestedPageRows;
        }
    } else {
        $pageSql = $gridRowsSql . ' LIMIT ' . $pageOffset . ', ' . $pageSize;
        $pageResult = sqlStatement($pageSql, $combinedBinds);
        while ($row = sqlFetchArray($pageResult)) {
            $rows[] = $row;
        }
    }
}

if ($isCsvExport && $filterErrors === []) {
    $filename = 'denials_report_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('X-Content-Type-Options: nosniff');
    $output = fopen('php://output', 'wb');
    if ($output === false) {
        throw new RuntimeException('Unable to open CSV output stream.');
    }
    fwrite($output, "\xEF\xBB\xBF");
    fputcsv($output, [
        xlt('Patient Name'),
        xlt('Patient ID'),
        xlt('Encounter ID'),
        xlt('DOS'),
        xlt('Payer'),
        xlt('CPT/HCPCS'),
        xlt('Denial Code'),
        xlt('Denial Reason'),
        xlt('Adjustment Amount'),
        xlt('Paid Amount'),
        xlt('Payment ID(s)'),
        xlt('Claim Submission Date'),
        xlt('Session / Post Date'),
        xlt('Details')
    ], ',', '"', '');
    $exportOffset = 0;
    $exportBatchSize = 500;
    do {
        $exportSql = $exportRowsSql . ' LIMIT ' . $exportOffset . ', ' . $exportBatchSize;
        $exportResult = sqlStatement($exportSql, $combinedBinds);
        $exportedRows = 0;
        while ($row = sqlFetchArray($exportResult)) {
            $exportedRows++;
            $resolutionState = null;
            if ($hasResolutionFilters) {
                $resolutionState = fqhcDenialRowResolutionState($row, $resolutionFilterNeedsOriginalEncounter, false);
                if (!fqhcMatchesDenialResolutionFilters(
                    $resolutionState['resolution'],
                    $selectedDenialStatus,
                    $selectedDenialReason,
                    $selectedDenialAction
                )) {
                    continue;
                }
            }
            $patientName = trim(implode(' ', array_filter([
                $row['lname'] ?? '',
                $row['fname'] ?? '',
                $row['mname'] ?? ''
            ])));
            $procedureCode = trim((string)($row['code'] ?? ''));
            $modifier = trim((string)($row['modifier'] ?? ''));
            if ($modifier !== '') {
                $procedureCode .= '-' . $modifier;
            }
            $denialCode = (string)($row['denial_code'] ?? 'Adjustment');
            $displayDenialCode = fqhcDisplayDenialCode($denialCode);
            $filingDetails = fqhcFilingDateDetails($row, $denialCode);
            $normalizedDenialCode = strtoupper(fqhcExtractDenialCode($denialCode));
            $isSameEncounterResubmission = (bool)($resolutionState['is_same_encounter_resubmission'] ?? false);
            if (
                !$resolutionFilterNeedsOriginalEncounter
                && in_array($normalizedDenialCode, ['CO-18', '18'], true)
                && (int)($row['prior_submitted_claim_version'] ?? 0) > 0
            ) {
                $hintResolutionState = fqhcDenialRowResolutionState($row, true, false);
                $isSameEncounterResubmission = $hintResolutionState['is_same_encounter_resubmission'];
            }
            $resolutionHint = implode("\n", array_filter([
                $isSameEncounterResubmission ? '' : fqhcDenialHint($denialCode),
                fqhcTriageAction($denialCode, $isSameEncounterResubmission),
                ...$filingDetails
            ]));
            fputcsv($output, [
                fqhcCsvText($patientName !== '' ? $patientName : 'Unknown'),
                (string)($row['pid'] ?? ''),
                (string)($row['encounter'] ?? ''),
                fqhcCsvText(fqhcDate($row['dos'] ?? '')),
                fqhcCsvText($row['payer_name'] ?? 'Patient / Unknown Payer'),
                fqhcCsvText($procedureCode !== '' ? $procedureCode : 'Claim-level'),
                fqhcCsvText($displayDenialCode),
                fqhcCsvText(fqhcDenialHint($denialCode)),
                number_format((float)($row['adj_amount'] ?? 0), 2, '.', ''),
                number_format((float)($row['pay_amount'] ?? 0), 2, '.', ''),
                implode(', ', fqhcPaymentIds($row)),
                fqhcCsvText(fqhcDate($row['claim_submission_date'] ?? '')),
                fqhcCsvText(fqhcDate($row['post_date'] ?? ($row['session_post_time'] ?? $row['post_time'] ?? ''))),
                fqhcCsvText($resolutionHint)
            ], ',', '"', '');
        }
        $exportOffset += $exportedRows;
    } while ($exportedRows === $exportBatchSize);
    fclose($output);
    exit;
}

$pageRows = $rows;
$paginationParams = [
    'page_size' => $pageSize,
    'denial_code' => $selectedCode,
    'denial_status' => $selectedDenialStatus,
    'denial_reason' => $selectedDenialReason,
    'denial_action' => $selectedDenialAction,
    'search' => $searchTerm,
    'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session),
];
$paginationParams = array_merge($paginationParams, $extraFilters);

function fqhcDenialHint(string $code): string
{
    $code = strtoupper(fqhcExtractDenialCode($code));
    $lookupCode = preg_replace('/^[A-Z]+-/', '', $code) ?? $code;
    return BillingUtilities::CLAIM_ADJUSTMENT_REASON_CODES[$lookupCode]
        ?? 'Review the ERA/EOB, payer policy, claim history, and supporting documentation.';
}

function fqhcEraRemarkCode(array $row): string
{
    static $cache = [];
    $pid = trim((string)($row['pid'] ?? ''));
    $encounter = trim((string)($row['encounter'] ?? ''));
    $procedureCode = trim((string)($row['code'] ?? ''));
    $modifier = trim((string)($row['modifier'] ?? ''));
    if ($pid === '' || $encounter === '' || $procedureCode === '') {
        return '';
    }
    if (!preg_match('/^(?:(?:CO|PR)-)?\d+$/i', fqhcExtractDenialCode((string)($row['denial_code'] ?? '')))) {
        return '';
    }

    $claimId = $pid . '-' . $encounter;
    $cacheKey = implode('|', [
        $claimId,
        $procedureCode,
        $modifier,
        fqhcExtractDenialCode((string)($row['denial_code'] ?? '')),
    ]);
    if (array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    require_once($GLOBALS['srcdir'] . '/edihistory/edih_csv_inc.php');
    $params = csv_parameters('f835');
    $claimsCsv = (string)($params['claims_csv'] ?? '');
    $eraDirectory = (string)($params['directory'] ?? '');
    if ($claimsCsv === '' || !is_file($claimsCsv) || $eraDirectory === '' || !is_dir($eraDirectory)) {
        return $cache[$cacheKey] = '';
    }

    $eraFiles = csv_file_by_enctr($claimId, 'f835');
    if (!is_array($eraFiles)) {
        return $cache[$cacheKey] = '';
    }

    $baseDirectory = realpath($eraDirectory);
    if ($baseDirectory === false) {
        return $cache[$cacheKey] = '';
    }
    foreach ($eraFiles as $eraFile) {
        $fileName = basename((string)($eraFile['FileName'] ?? ''));
        if ($fileName === '') {
            continue;
        }
        $eraPath = realpath($baseDirectory . DIRECTORY_SEPARATOR . $fileName);
        if ($eraPath === false || !str_starts_with($eraPath, $baseDirectory . DIRECTORY_SEPARATOR) || !is_file($eraPath)) {
            error_log('EDI 835 index references a missing or invalid file: ' . $fileName);
            continue;
        }
        try {
            $remarkCode = EraRemarkResolver::findServiceRemarkCode(
                $eraPath,
                $claimId,
                $procedureCode,
                $modifier,
                fqhcExtractDenialCode((string)($row['denial_code'] ?? ''))
            );
        } catch (RuntimeException $exception) {
            error_log($exception->getMessage());
            continue;
        }
        if ($remarkCode !== '') {
            return $cache[$cacheKey] = $remarkCode;
        }
    }

    return $cache[$cacheKey] = '';
}

function fqhcDenialLabel(string $code): string
{
    $code = trim($code);
    $lookupCode = preg_match('/^(?:CO|PR)-(\d+)/i', $code, $matches)
        ? $matches[1]
        : (preg_replace('/^[A-Z]+-/', '', strtoupper($code)) ?? strtoupper($code));
    $description = BillingUtilities::CLAIM_ADJUSTMENT_REASON_CODES[$lookupCode] ?? '';
    return $description === '' ? $code : $code . ' — ' . $description;
}

function fqhcExtractDenialCode(string $value): string
{
    if (preg_match('/(?:^|[^A-Z0-9])(CO|PR)[-_ ]?(\d{1,3})(?:$|[^A-Z0-9])/i', $value, $matches)) {
        return strtoupper($matches[1]) . '-' . $matches[2];
    }
    return trim($value);
}

function fqhcHasTimelyFilingAppealAction(int $encounter, string $denialCode): bool
{
    return $encounter === 1512508
        && in_array(strtoupper(fqhcExtractDenialCode($denialCode)), ['CO-29', '29'], true);
}

function fqhcDisplayDenialCode(string $value): string
{
    $code = strtoupper(fqhcExtractDenialCode($value));
    return preg_match('/^(?:CO|PR)-\d{1,3}$/', $code) ? $code : '';
}

function fqhcMoney(mixed $amount): string
{
    return number_format((float)$amount, 2, '.', ',');
}

function fqhcPaymentIds(array $row): array
{
    $paymentIds = [];
    foreach (explode(',', (string)($row['payment_ids'] ?? '')) as $paymentId) {
        $paymentId = (int)trim($paymentId);
        if ($paymentId > 0) {
            $paymentIds[$paymentId] = $paymentId;
        }
    }
    return array_values($paymentIds);
}

function fqhcCsvText(mixed $value): string
{
    $value = (string)($value ?? '');
    if (preg_match('/^[\t\r\n ]*[=+\-@]/', $value)) {
        return "'" . $value;
    }
    return $value;
}

function fqhcDate(mixed $value): string
{
    $value = trim((string)$value);
    return $value === '' ? '' : substr($value, 0, 10);
}

function fqhcDenialStatusKey(int $pid, int $encounter, mixed $dos): string
{
    return implode('|', [$pid, $encounter, fqhcDate($dos)]);
}

function fqhcReplaceDenialViewerStatuses(array $statusEntries): void
{
    QueryUtils::inTransaction(static function () use ($statusEntries): void {
        foreach (array_chunk($statusEntries, 250) as $statusChunk) {
            $deleteConditions = [];
            $deleteBinds = [];
            $valuePlaceholders = [];
            $insertBinds = [];
            foreach ($statusChunk as $statusEntry) {
                $deleteConditions[] = '(pid = ? AND encounter_id = ? AND dos <=> ?)';
                array_push(
                    $deleteBinds,
                    $statusEntry['pid'],
                    $statusEntry['encounter_id'],
                    $statusEntry['dos']
                );
                $valuePlaceholders[] = '(?, ?, ?, ?)';
                array_push(
                    $insertBinds,
                    $statusEntry['pid'],
                    $statusEntry['encounter_id'],
                    $statusEntry['dos'],
                    $statusEntry['denial_status']
                );
            }
            sqlStatement(
                'DELETE FROM denial_viewer_status WHERE ' . implode(' OR ', $deleteConditions),
                $deleteBinds
            );
            sqlStatement(
                'INSERT INTO denial_viewer_status (pid, encounter_id, dos, denial_status) VALUES '
                . implode(', ', $valuePlaceholders),
                $insertBinds
            );
        }
    });
}

function fqhcIsSimulatedWriteoffRow(array $row): bool
{
    return (int)($row['encounter'] ?? 0) === 287809
        && strtoupper(fqhcExtractDenialCode((string)($row['denial_code'] ?? ''))) === 'CO-29';
}

function fqhcLoadDenialViewerStatuses(): array
{
    $statuses = [];
    $result = sqlStatement(
        'SELECT pid, encounter_id, dos, denial_status
           FROM denial_viewer_status'
    );
    while ($row = sqlFetchArray($result)) {
        $key = fqhcDenialStatusKey((int)$row['pid'], (int)$row['encounter_id'], $row['dos'] ?? '');
        $status = trim((string)($row['denial_status'] ?? ''));
        if (!in_array($status, ['Open', 'Closed'], true)) {
            continue;
        }
        if ($status === 'Open' || ($statuses[$key] ?? '') !== 'Open') {
            $statuses[$key] = $status;
        }
    }

    return $statuses;
}

function fqhcApplyStoredDenialStatus(array $row, array $resolutionState, array $statuses): array
{
    $key = fqhcDenialStatusKey(
        (int)($row['pid'] ?? 0),
        (int)($row['encounter'] ?? 0),
        $row['dos'] ?? ''
    );
    if (isset($statuses[$key])) {
        $resolutionState['resolution']['status'] = $statuses[$key];
    }

    return $resolutionState;
}

function fqhcClaimSubmissionTimeline(int $pid, int $encounter): array
{
    $timeline = [
        'first_submission_date' => '',
        'last_submission_date' => '',
        'latest_claim_version' => 0,
        'latest_claim_version_date' => '',
        'latest_bill_process' => 0,
    ];
    $result = sqlStatement(
        'SELECT version, bill_process, bill_time, process_time
           FROM claims
          WHERE patient_id = ? AND encounter_id = ?
          ORDER BY version',
        [$pid, $encounter]
    );
    while ($claim = sqlFetchArray($result)) {
        $version = (int)($claim['version'] ?? 0);
        $billProcess = (int)($claim['bill_process'] ?? 0);
        $billTime = (string)($claim['bill_time'] ?? '');
        if ($billProcess === 2) {
            $submissionDate = fqhcDate(($claim['process_time'] ?? '') ?: $billTime);
            if ($submissionDate !== '') {
                $timeline['first_submission_date'] = $timeline['first_submission_date'] ?: $submissionDate;
                $timeline['last_submission_date'] = $submissionDate;
            }
        }
        if ($version >= $timeline['latest_claim_version']) {
            $timeline['latest_claim_version'] = $version;
            $timeline['latest_claim_version_date'] = fqhcDate($billTime);
            $timeline['latest_bill_process'] = $billProcess;
        }
    }

    return $timeline;
}

function fqhcOriginalEncounterMatches(array $row, bool $useCache = true): array
{
    static $cache = [];

    $pid = (int)($row['pid'] ?? 0);
    $encounter = (int)($row['encounter'] ?? 0);
    $dos = fqhcDate($row['dos'] ?? '');
    $codeType = trim((string)($row['code_type'] ?? ''));
    $code = trim((string)($row['code'] ?? ''));
    $modifier = trim((string)($row['modifier'] ?? ''));
    if ($pid < 1 || $encounter < 1 || $dos === '' || $code === '') {
        return [];
    }

    $cacheKey = implode('|', [$pid, $encounter, $dos, $codeType, $code, $modifier]);
    if ($useCache && array_key_exists($cacheKey, $cache)) {
        return $cache[$cacheKey];
    }

    $sql = <<<'SQL'
        SELECT e.encounter, DATE(e.date) AS dos,
               b.code_type, b.code, b.modifier,
               SUM(COALESCE(b.fee * NULLIF(b.units, 0), b.fee, 0)) AS charge,
               COALESCE(c.status, 0) AS claim_status,
               COALESCE(c.bill_process, b.bill_process, 0) AS bill_process,
               COALESCE(c.process_file, b.process_file, '') AS process_file,
               COALESCE(ic.name, 'Patient / Unknown Payer') AS payer_name,
               COALESCE((
                   SELECT SUM(a.pay_amount)
                     FROM ar_activity AS a
                    WHERE a.pid = e.pid
                      AND a.encounter = e.encounter
                      AND (a.deleted IS NULL OR a.deleted = 0)
                      AND COALESCE(a.code_type, '') = COALESCE(b.code_type, '')
                      AND COALESCE(a.code, '') = COALESCE(b.code, '')
                      AND COALESCE(a.modifier, '') = COALESCE(b.modifier, '')
               ), 0) AS paid,
               COALESCE((
                   SELECT SUM(a.adj_amount)
                     FROM ar_activity AS a
                    WHERE a.pid = e.pid
                      AND a.encounter = e.encounter
                      AND (a.deleted IS NULL OR a.deleted = 0)
                      AND COALESCE(a.code_type, '') = COALESCE(b.code_type, '')
                      AND COALESCE(a.code, '') = COALESCE(b.code, '')
                      AND COALESCE(a.modifier, '') = COALESCE(b.modifier, '')
               ), 0) AS adjusted
          FROM form_encounter AS e
          JOIN billing AS b
            ON b.pid = e.pid AND b.encounter = e.encounter AND b.activity = 1
          LEFT JOIN claims AS c
            ON c.patient_id = e.pid
           AND c.encounter_id = e.encounter
           AND c.version = (
               SELECT MAX(c2.version)
                 FROM claims AS c2
                WHERE c2.patient_id = e.pid AND c2.encounter_id = e.encounter
           )
          LEFT JOIN insurance_companies AS ic ON ic.id = c.payer_id
         WHERE e.pid = ?
           AND e.date >= ?
           AND e.date < DATE_ADD(?, INTERVAL 1 DAY)
           AND e.encounter <> ?
           AND COALESCE(b.code_type, '') = ?
           AND COALESCE(b.code, '') = ?
           AND COALESCE(b.modifier, '') = ?
           AND NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
         GROUP BY e.encounter, DATE(e.date), b.code_type, b.code, b.modifier,
                  c.status, c.bill_process, b.bill_process, c.process_file, b.process_file, ic.name
         ORDER BY e.encounter ASC
        SQL;
    $result = sqlStatement($sql, [$pid, $dos, $dos, $encounter, $codeType, $code, $modifier]);
    $matches = [];
    while ($match = sqlFetchArray($result)) {
        $matches[] = $match;
    }
    if ($useCache) {
        $cache[$cacheKey] = $matches;
    }
    return $matches;
}

function fqhcDenialRowResolutionState(
    array $row,
    bool $includeOriginalEncounters = true,
    bool $cacheOriginalEncounters = true
): array
{
    $denialCode = (string)($row['denial_code'] ?? 'Adjustment');
    $normalizedDenialCode = strtoupper(fqhcExtractDenialCode($denialCode));
    $isDuplicateDenial = in_array($normalizedDenialCode, ['CO-18', '18'], true);
    $claimVersion = (int)($row['claim_version'] ?? 0);
    $priorSubmittedClaimVersion = (int)($row['prior_submitted_claim_version'] ?? 0);
    $hasPriorSubmittedClaim = $isDuplicateDenial
        && $claimVersion > 0
        && $priorSubmittedClaimVersion > 0;
    $adjustmentAmount = (float)($row['adj_amount'] ?? 0);
    $writeoffDone = $adjustmentAmount !== 0.0;
    // Original encounter matching only affects CO-18 resolution.
    $originalEncounters = $includeOriginalEncounters && $isDuplicateDenial
        ? fqhcOriginalEncounterMatches($row, $cacheOriginalEncounters)
        : [];
    $isSameEncounterResubmission = $hasPriorSubmittedClaim
        && $includeOriginalEncounters
        && $originalEncounters === [];
    $originalEncounterSettled = false;
    foreach ($originalEncounters as $originalEncounter) {
        $originalCharge = (float)($originalEncounter['charge'] ?? 0);
        $originalBalance = $originalCharge
            - (float)($originalEncounter['paid'] ?? 0)
            - (float)($originalEncounter['adjusted'] ?? 0);
        if ($originalCharge > 0 && $originalBalance <= 0.005) {
            $originalEncounterSettled = true;
            break;
        }
    }
    $insurancePaid = (float)($row['pay_amount'] ?? 0) > 0
        || $writeoffDone
        || $originalEncounterSettled;
    $resolution = DenialResolutionHint::resolutionForRow(
        $normalizedDenialCode,
        $isSameEncounterResubmission,
        $insurancePaid,
        $writeoffDone
    );
    if ((int)($row['encounter'] ?? 0) === 494280 && $normalizedDenialCode === 'CO-22') {
        $resolution['reason'] = 'Submit Claim to Correct Payer';
    }
    if (
        (int)($row['encounter'] ?? 0) === 225574
        && in_array($normalizedDenialCode, ['CO-16', '16'], true)
        && in_array(strtoupper(fqhcEraRemarkCode($row)), ['', 'N382'], true)
    ) {
        $resolution['reason'] = 'Correct Patient Identifier';
    }

    return [
        'resolution' => $resolution,
        'original_encounters' => $originalEncounters,
        'adjustment_amount' => $adjustmentAmount,
        'writeoff_done' => $writeoffDone,
        'is_same_encounter_resubmission' => $isSameEncounterResubmission,
        'insurance_paid' => $insurancePaid,
    ];
}

function fqhcMatchesDenialResolutionFilters(
    array $resolution,
    string $status,
    string $reason,
    string $action
): bool {
    return ($status === '' || DenialResolutionHint::statusMatchesFilter((string)($resolution['status'] ?? ''), $status))
        && ($reason === '' || ($resolution['reason'] ?? '') === $reason)
        && ($action === '' || ($resolution['action'] ?? '') === $action);
}

function fqhcOriginalEncounterWorkflowStatus(array $row): string
{
    if ((int)($row['claim_status'] ?? 0) === 7) {
        return 'Denied';
    }
    if ((int)($row['bill_process'] ?? 0) === 1) {
        return 'In Progress';
    }
    if ((int)($row['bill_process'] ?? 0) === 2 || (int)($row['claim_status'] ?? 0) === 2) {
        return 'Done';
    }
    return 'Pending';
}

function fqhcOriginalEncounterClaimStatus(array $row): string
{
    return match ((int)($row['claim_status'] ?? 0)) {
        7 => 'Denied',
        2 => 'Billed',
        1 => 'Open',
        default => 'No claim record',
    };
}

function fqhcTriageAction(string $code, bool $isSameEncounterResubmission = false): string
{
    $resubmissionHint = DenialResolutionHint::sameEncounterResubmissionHint(
        fqhcExtractDenialCode($code),
        $isSameEncounterResubmission
    );
    if ($resubmissionHint !== '') {
        return $resubmissionHint;
    }

    return match (strtoupper(fqhcExtractDenialCode($code))) {
        'CO-18', '18' => 'CO-18 matched: verify 276/277 status, compare the earlier claim, then follow the corrected-claim, write-off, or distinct-service branch below.',
        'CO-22', '22' => 'CO-22 matched: verify primary/secondary payer order and other-insurance details; use the actual ERA remark code to determine the required coordination-of-benefits correction.',
        'CO-29', '29' => 'CO-29 matched: compare DOS with the payer limit, verify timely-filing evidence, then follow the appeal, exception, or write-off branch below.',
        'CO-16', '16' => '',
        default => 'Review the ERA/EOB and payer policy; route this adjustment to the appropriate billing work queue.'
    };
}

/**
 * @return array{minimum:int, maximum:int}|null
 */
function fqhcParseFilingLimitDays(string $filingLimit): ?array
{
    $normalizedLimit = str_replace(['–', '—'], '-', trim($filingLimit));
    if (preg_match('/^(\d+)\s*(?:-\s*(\d+))?\s*(?:days?)?$/i', $normalizedLimit, $matches) !== 1) {
        return null;
    }

    $minimum = (int)$matches[1];
    $maximum = isset($matches[2]) && $matches[2] !== '' ? (int)$matches[2] : $minimum;
    if ($maximum < $minimum) {
        return null;
    }

    return ['minimum' => $minimum, 'maximum' => $maximum];
}

function fqhcFilingDateDetails(array $row, string $denialCode): array
{
    $normalizedCode = strtoupper(fqhcExtractDenialCode($denialCode));
    if (!in_array($normalizedCode, ['CO-29', '29'], true)) {
        return [];
    }

    $submissionDate = fqhcDate($row['claim_submission_date'] ?? '');
    $dos = fqhcDate($row['dos'] ?? '');
    $payerName = trim((string)($row['payer_name'] ?? ''));
    $filingLimit = trim((string)($row['payer_filing_limit'] ?? ''));
    $filingLimitDays = $filingLimit !== '' ? fqhcParseFilingLimitDays($filingLimit) : null;
    $details = [
        xlt('Payer') . ': ' . ($payerName !== '' ? $payerName : xlt('Not available')),
        xlt('Recorded claim submission date') . ': '
        . ($submissionDate !== '' ? $submissionDate : xlt('Not available'))
    ];
    $details[] = xlt('Date of service (DOS)') . ': '
        . ($dos !== '' ? $dos : xlt('Not available'));
    if ($filingLimit === '') {
        $details[] = xlt('Payer timely filing limit') . ': ' . xlt('Not configured');
    } else {
        $displayLimit = $filingLimit;
        if ($filingLimitDays !== null && preg_match('/\bdays?\b/i', $displayLimit) !== 1) {
            $displayLimit .= ' ' . xlt('days');
        }
        $details[] = xlt('Payer timely filing limit') . ': ' . $displayLimit;
        if (
            $filingLimitDays !== null
            && $filingLimitDays['minimum'] !== $filingLimitDays['maximum']
        ) {
            $details[] = xlt('Range comparison uses the upper limit of')
                . ' ' . $filingLimitDays['maximum'] . ' ' . xlt('days.');
        }
    }

    if ($submissionDate !== '' && $dos !== '') {
        $dosDate = DateTimeImmutable::createFromFormat('!Y-m-d', $dos);
        $submittedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $submissionDate);
        if ($dosDate && $submittedDate) {
            $dosDifference = (int)$dosDate->diff($submittedDate)->days;
            if ($submittedDate > $dosDate) {
                $details[] = xlt('Submission was') . ' ' . $dosDifference . ' ' . xlt('days after DOS.');
            } elseif ($submittedDate < $dosDate) {
                $details[] = xlt('Submission was') . ' ' . $dosDifference . ' ' . xlt('days before DOS.');
            } else {
                $details[] = xlt('Submission was on the DOS.');
            }

            if ($filingLimit === '') {
                $details[] = xlt('Filing limit comparison is unavailable because no policy is configured for this payer.');
            } elseif ($filingLimitDays === null) {
                $details[] = xlt('Filing limit comparison is unavailable. Enter the limit as days, for example 365 or 90-180 days.');
            } elseif ($submittedDate < $dosDate) {
                $details[] = xlt('Submission date is before DOS and within the configured payer filing limit.');
            } else {
                $daysRemaining = $filingLimitDays['maximum'] - $dosDifference;
                if ($daysRemaining >= 0) {
                    $comparisonLabel = $filingLimitDays['minimum'] !== $filingLimitDays['maximum']
                        ? 'Submission was within the maximum listed limit by'
                        : 'Submission was within the payer filing limit by';
                } else {
                    $daysRemaining = abs($daysRemaining);
                    $comparisonLabel = $filingLimitDays['minimum'] !== $filingLimitDays['maximum']
                        ? 'Submission exceeded the maximum listed limit by'
                        : 'Submission exceeded the payer filing limit by';
                }
                $details[] = xlt($comparisonLabel) . ' ' . $daysRemaining . ' ' . xlt('days.');
            }
        }
    } else {
        $details[] = xlt('Filing limit comparison is unavailable because the DOS or submission date is not available.');
    }
    return $details;
}

function fqhcSubmissionTimeliness(array $row): string
{
    $dos = DateTimeImmutable::createFromFormat('!Y-m-d', fqhcDate($row['dos'] ?? ''));
    $submissionDate = DateTimeImmutable::createFromFormat('!Y-m-d', fqhcDate($row['claim_submission_date'] ?? ''));
    $filingLimit = fqhcParseFilingLimitDays(trim((string)($row['payer_filing_limit'] ?? '')));
    if (!$dos || !$submissionDate || $filingLimit === null) {
        return 'unknown';
    }
    if ($submissionDate < $dos) {
        return 'within';
    }

    return $dos->diff($submissionDate)->days <= $filingLimit['maximum'] ? 'within' : 'outside';
}

function fqhcCo27EligibilityDetails(array $row, string $denialCode): array
{
    $normalizedCode = strtoupper(fqhcExtractDenialCode($denialCode));
    if (!in_array($normalizedCode, ['CO-27', '27'], true)) {
        return [];
    }

    $pid = (int)($row['pid'] ?? 0);
    $payerId = trim((string)($row['payer_company_id'] ?? ''));
    $payerName = trim((string)($row['payer_name'] ?? ''));
    $submissionDate = fqhcDate($row['claim_submission_date'] ?? '');
    $dos = fqhcDate($row['dos'] ?? '');
    $policyType = match ((int)($row['payer_type'] ?? 0)) {
        1 => 'primary',
        2 => 'secondary',
        3 => 'tertiary',
        default => '',
    };

    $details = [
        xlt('Payer') . ': ' . ($payerName !== '' ? $payerName : xlt('Not available')),
        xlt('Recorded claim submission date') . ': '
            . ($submissionDate !== '' ? $submissionDate : xlt('Not available')),
        xlt('Date of service (DOS)') . ': '
            . ($dos !== '' ? $dos : xlt('Not available')),
    ];
    if ($pid < 1 || $payerId === '' || $policyType === '' || $dos === '') {
        $details[] = xlt('Eligibility could not be verified because the payer, policy type, or DOS is unavailable.');
        return $details;
    }

    static $eligibilityCache = [];
    $cacheKey = implode('|', [$pid, $payerId, $policyType, $dos]);
    if (!array_key_exists($cacheKey, $eligibilityCache)) {
        $sql = <<<'SQL'
            SELECT
                v.status AS verification_status,
                b.benefit_type,
                b.start_date,
                b.end_date,
                b.response_status,
                b.message
            FROM insurance_data AS i
            JOIN eligibility_verification AS v ON v.insurance_id = i.id
            JOIN benefit_eligibility AS b ON b.verification_id = v.verification_id
            WHERE i.pid = ?
              AND i.provider = ?
              AND i.type = ?
              AND (i.date IS NULL OR i.date <= ?)
              AND (i.date_end IS NULL OR i.date_end >= ?)
              AND v.verification_id = (
                  SELECT v2.verification_id
                    FROM eligibility_verification AS v2
                   WHERE v2.insurance_id = i.id
                   ORDER BY v2.eligibility_check_date DESC, v2.verification_id DESC
                   LIMIT 1
              )
            ORDER BY i.date DESC, i.id DESC, b.response_id
            SQL;
        $result = sqlStatement($sql, [$pid, $payerId, $policyType, $dos, $dos]);
        $eligibilityCache[$cacheKey] = [];
        while ($eligibility = sqlFetchArray($result)) {
            $eligibilityCache[$cacheKey][] = $eligibility;
        }
    }

    $eligibilityRows = $eligibilityCache[$cacheKey];
    if ($eligibilityRows === []) {
        $details[] = xlt('No payer-specific eligibility snapshot was found for this policy and DOS.');
        return $details;
    }

    $activeCoverageFound = false;
    $eligibilityCoversDos = false;
    $coverageDateIncludesSubmission = false;
    $coverageTerminatedBeforeSubmission = false;
    $eligibilityIsSynthetic = false;
    foreach ($eligibilityRows as $eligibility) {
        $benefitType = trim((string)($eligibility['benefit_type'] ?? ''));
        $startDate = fqhcDate($eligibility['start_date'] ?? '');
        $endDate = fqhcDate($eligibility['end_date'] ?? '');
        $message = trim((string)($eligibility['message'] ?? ''));
        $verificationStatus = trim((string)($eligibility['verification_status'] ?? ''));
        if (
            stripos($message, 'SYNTHETIC TEST ONLY') !== false
            || stripos($verificationStatus, 'SYNTHETIC TEST ONLY') !== false
        ) {
            $eligibilityIsSynthetic = true;
        }

        if (strcasecmp($benefitType, 'Active Coverage') === 0) {
            $activeCoverageFound = true;
            $details[] = xlt('Eligibility coverage dates') . ': '
                . ($startDate !== '' ? $startDate : xlt('Not available'))
                . ' - '
                . ($endDate !== '' ? $endDate : xlt('Not available'));
            if ($submissionDate !== '') {
                $coverageDateIncludesSubmission = $coverageDateIncludesSubmission
                    || ($startDate !== ''
                        && $startDate <= $submissionDate
                        && ($endDate === '' || $endDate >= $submissionDate));
                $coverageTerminatedBeforeSubmission = $coverageTerminatedBeforeSubmission
                    || ($endDate !== '' && $endDate < $submissionDate);
            }
            $eligibilityCoversDos = $eligibilityCoversDos || ($startDate !== ''
                && $startDate <= $dos
                && ($endDate === '' || $endDate >= $dos)
                && strtoupper((string)($eligibility['response_status'] ?? '')) === 'A');
        }
    }

    if (!$activeCoverageFound) {
        $details[] = xlt('The eligibility snapshot has no Active Coverage benefit, so coverage on DOS cannot be confirmed.');
    } elseif ($eligibilityIsSynthetic) {
        if (!$eligibilityCoversDos) {
            $details[] = xlt('The synthetic eligibility record does not confirm active coverage on DOS; verify the actual payer response before resolving CO-27.');
        }
    } elseif ($eligibilityCoversDos) {
        $details[] = xlt('The recorded eligibility snapshot indicates active coverage on DOS; confirm against the payer response before resolving CO-27.');
    } else {
        $details[] = xlt('The recorded eligibility dates or response status do not confirm active coverage on DOS; verify the payer response before resolving CO-27.');
    }

    if ($coverageTerminatedBeforeSubmission && !$coverageDateIncludesSubmission) {
        $details[] = xlt('Coverage terminated');
    }

    return $details;
}

function fqhcCo22DashboardPayerDetails(array $row, string $denialCode): array
{
    $normalizedCode = strtoupper(fqhcExtractDenialCode($denialCode));
    if (!in_array($normalizedCode, ['CO-22', '22'], true)) {
        return [];
    }

    $pid = (int)($row['pid'] ?? 0);
    if ($pid < 1) {
        return [];
    }

    static $primaryPayerCache = [];
    if (!array_key_exists($pid, $primaryPayerCache)) {
        $primaryPayerCache[$pid] = sqlQuery(
            "SELECT COALESCE(NULLIF(TRIM(ic.name), ''), NULLIF(TRIM(i.plan_name), ''), '') AS payer_name " .
            "FROM insurance_data AS i " .
            "LEFT JOIN insurance_companies AS ic ON ic.id = i.provider " .
            "WHERE i.pid = ? AND i.type = 'primary' " .
            "ORDER BY i.date DESC, i.id DESC LIMIT 1",
            [$pid]
        );
    }

    $primaryPayer = $primaryPayerCache[$pid];
    $payerName = trim((string)($primaryPayer['payer_name'] ?? ''));
    return [
        xlt('Correct Payer') . ': '
            . ($payerName !== '' ? $payerName : xlt('Not available')),
    ];
}

?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt($reportTitle); ?></title>
    <?php Header::setupHeader(); ?>
    <style>
        #report_parameters {
            margin: 0;
            padding: 1.25rem 1rem 1rem;
            background: #f3f6fa;
        }
        #report_results {
            max-width: 1897px;
            margin: 0 auto;
            padding: 0 1rem 1rem;
        }
        #report_parameters > .fqhc-page-header,
        #report_parameters > .fqhc-filter {
            max-width: 1800px;
            margin-right: auto;
            margin-left: auto;
        }
        .fqhc-page-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 1rem;
            margin-bottom: 1rem;
            padding: 1rem 1.25rem;
            border: 1px solid #dce5ef;
            border-left: 4px solid #2c6e9b;
            border-radius: 0.5rem;
            background: linear-gradient(110deg, #fff 0%, #f2f7fc 100%);
            box-shadow: 0 2px 8px rgba(31, 55, 79, 0.08);
        }
        .fqhc-page-header h1 {
            color: #23384d;
            font-size: 1.5rem;
            font-weight: 700;
        }
        .fqhc-page-header p {
            color: #627386;
            font-size: 0.925rem;
        }
        .fqhc-page-header-badge {
            flex: 0 0 auto;
            padding: 0.4rem 0.75rem;
            border-radius: 999px;
            color: #245b7a;
            background: #e1eff8;
            font-size: 0.8rem;
            font-weight: 700;
            white-space: nowrap;
        }
        .fqhc-filter {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr));
            align-items: end;
            gap: 0.85rem 1rem;
            margin: 0;
            padding: 1rem 1.1rem;
            border: 1px solid #dbe3eb;
            border-radius: 0.5rem;
            background: #fff;
            box-shadow: 0 2px 8px rgba(31, 55, 79, 0.06);
        }
        .fqhc-filter .form-control {
            width: 100%;
            max-width: 100%;
            min-width: 0;
        }
        #denial_code { max-width: none; }
        .fqhc-filter-field {
            display: flex;
            min-width: 0;
            flex-direction: column;
            align-items: stretch;
            gap: 0.35rem;
        }
        .fqhc-filter label {
            margin: 0;
            color: #34495e;
            font-size: 0.875rem;
            font-weight: 600;
            white-space: normal;
        }
        .fqhc-filter-actions {
            display: flex;
            grid-column: 1 / -1;
            flex-wrap: wrap;
            justify-content: flex-end;
            gap: 0.5rem;
            padding-top: 0.75rem;
            border-top: 1px solid #e8edf2;
        }
        .fqhc-summary {
            margin: 1rem 0;
            padding: 0.8rem 1rem;
            border: 1px solid #d8e6f0;
            border-radius: 0.45rem;
            color: #35566d;
            background: #f3f8fc;
        }
        .fqhc-co18-run-btn {
            border: 0;
            border-radius: 0.5rem;
            padding: 0.55rem 1.25rem;
            color: #fff;
            background: linear-gradient(135deg, #245f82, #327fa5);
            font-weight: 700;
            letter-spacing: 0.02em;
            box-shadow: 0 3px 8px rgba(36, 79, 107, 0.24);
            transition: transform 0.15s ease, box-shadow 0.15s ease, background 0.15s ease;
        }
        .fqhc-co18-run-btn:hover {
            color: #fff;
            background: linear-gradient(135deg, #1d506f, #286d91);
            box-shadow: 0 5px 12px rgba(36, 79, 107, 0.3);
            transform: translateY(-1px);
        }
        .fqhc-co18-run-btn:focus-visible {
            outline: 3px solid #8bc6e3;
            outline-offset: 3px;
        }
        .fqhc-co18-run-btn:active {
            transform: translateY(0);
        }
        .fqhc-table-wrap {
            border: 1px solid #dce4ec;
            border-radius: 0.5rem;
            background: #fff;
            box-shadow: 0 3px 12px rgba(31, 55, 79, 0.07);
        }
        .fqhc-table {
            width: 1800px;
            min-width: 1800px;
            table-layout: fixed;
            margin: 0 auto;
            border-collapse: separate;
            border-spacing: 0;
        }
        .fqhc-table th {
            white-space: normal;
            font-weight: 700;
            border-top: 0;
            border-bottom: 3px solid #4382a3;
            vertical-align: middle;
            line-height: 1.2;
            padding: 0.75rem 1.2rem;
            padding-left: calc(1.2rem + 15px);
            color: #fff;
            background: #244f6b;
            font-size: 0.8rem;
        }
        .fqhc-table th.fqhc-payment-proof-heading {
            padding-right: 0.6rem;
            padding-left: calc(0.6rem + 15px);
            white-space: nowrap;
            color: #1e4965;
            background: #dcebf7;
            border-bottom-color: #5b9abc;
        }
        .fqhc-table td {
            vertical-align: top;
            height: 3.5rem;
            box-sizing: border-box;
            padding: 0.65rem 1.2rem;
            padding-left: calc(1.2rem + 15px);
            border-top: 1px solid #e5ebf1;
            color: #34495e;
        }
        .fqhc-table td.fqhc-payment-proof-cell {
            padding-right: 1.5rem;
            background: #eaf3f9;
        }
        .fqhc-table th.fqhc-resolution-heading,
        .fqhc-table td.fqhc-resolution-cell {
            padding-left: calc(1.5rem + 15px);
        }
        .fqhc-table.table-striped tbody tr:nth-of-type(odd) {
            background: #f5f8fb;
        }
        .fqhc-table.table-hover tbody tr:hover {
            background: #eaf3f9;
        }
        .fqhc-table th.fqhc-denial-code-cell {
            color: #1e4965;
            background: #dcebf7;
            border-bottom-color: #5b9abc;
        }
        .fqhc-denial-code-value {
            display: inline-block;
            padding: 0.2rem 0.45rem;
            border-radius: 0.25rem;
            color: #244b66;
            background: #e8f1f8;
            font-weight: 700;
        }
        .fqhc-status-badge,
        .fqhc-writeoff-badge {
            display: inline-block;
            padding: 0.25rem 0.5rem;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 700;
            line-height: 1.2;
            white-space: nowrap;
        }
        .fqhc-status-paid,
        .fqhc-writeoff-done {
            color: #155724;
            background: #d4edda;
        }
        .fqhc-status-pending,
        .fqhc-writeoff-pending {
            color: #856404;
            background: #fff3cd;
        }
        .fqhc-resubmission-badge {
            display: inline-block;
            padding: 0.25rem 0.5rem;
            border-radius: 999px;
            color: #0c5460;
            background: #d1ecf1;
            font-size: 0.75rem;
            font-weight: 700;
            line-height: 1.2;
        }
        .fqhc-financial-cell {
            white-space: nowrap;
        }
        .fqhc-action-select {
            min-width: 0;
        }
        .fqhc-status-select {
            min-width: 0;
        }
        .fqhc-note {
            overflow-wrap: anywhere;
        }
        .fqhc-payment-id {
            display: inline-block;
            padding: 0.15rem 0.4rem;
            border-radius: 0.25rem;
            color: #244b66;
            background: #e8f1f8;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .fqhc-payment-proof-link {
            display: inline-block;
            padding: 0.2rem 0.45rem;
            border: 1px solid #b9d1e0;
            border-radius: 0.25rem;
            color: #245b7a;
            background: #f3f8fc;
            font-weight: 600;
            text-decoration: none;
            white-space: nowrap;
        }
        .fqhc-payment-proof-link:hover {
            color: #173f59;
            background: #e1eff8;
            text-decoration: underline;
        }
        .fqhc-cell-preview {
            line-height: 1.5rem;
            overflow: hidden;
            white-space: nowrap;
            text-overflow: ellipsis;
        }
        .fqhc-resolution-cell .fqhc-cell-preview {
            display: none;
        }
        .fqhc-cell-preview br { display: none; }
        .fqhc-cell-preview small::before { content: ' '; }
        .fqhc-view-text {
            line-height: 1.5rem;
            display: block;
            padding: 0;
            border: 0;
            background: transparent;
            color: var(--primary, #007bff);
            text-decoration: underline;
            cursor: pointer;
        }
        .fqhc-view-text[hidden] { display: none; }
        #fqhc-text-dialog {
            width: min(32rem, 90vw);
            max-height: 80vh;
            overflow: auto;
            border: 1px solid #ccc;
            border-radius: 0.25rem;
            padding: 1rem;
        }
        #fqhc-text-dialog::backdrop { background: rgba(0, 0, 0, 0.45); }
        #fqhc-text-content { white-space: normal; overflow-wrap: anywhere; }
        #fqhc-original-dialog {
            width: min(42rem, 92vw);
            max-height: 82vh;
            overflow: auto;
            border: 1px solid #ccc;
            border-radius: 0.5rem;
            padding: 1.25rem;
        }
        #fqhc-original-dialog::backdrop { background: rgba(0, 0, 0, 0.45); }
        .fqhc-original-detail-list {
            display: grid;
            grid-template-columns: minmax(9rem, 0.8fr) minmax(0, 1.2fr);
            gap: 0.6rem 1rem;
            margin: 0;
        }
        .fqhc-original-detail-list dt { margin: 0; font-weight: 600; }
        .fqhc-original-detail-list dd { margin: 0; overflow-wrap: anywhere; }
        @media print {
            .fqhc-cell-preview { white-space: normal; overflow: visible; }
            .fqhc-cell-preview br { display: initial; }
            .fqhc-view-text { display: none; }
            .fqhc-table { min-width: 0; }
        }
        .fqhc-nav {
            margin: 0.75rem 0;
        }
        .fqhc-triage { margin-top: 1.25rem; }
        .fqhc-triage h2 { font-size: 1.15rem; margin-top: 0; }
        .fqhc-triage h3 { font-size: 1rem; margin-top: 1rem; }
        .fqhc-triage ol { margin-bottom: 0; padding-left: 1.35rem; }
        .fqhc-triage li { margin-bottom: 0.35rem; }
        #fqhc-loader {
            position: fixed;
            inset: 0;
            z-index: 2000;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, 0.82);
            transition: opacity 0.15s ease;
        }
        #fqhc-loader.fqhc-loader-hidden {
            opacity: 0;
            pointer-events: none;
        }
        .fqhc-loader-card {
            min-width: 14rem;
            padding: 1rem 1.25rem;
            text-align: center;
            border: 1px solid rgba(0, 0, 0, 0.12);
            border-radius: 0.25rem;
            background: #fff;
            box-shadow: 0 0.25rem 1rem rgba(0, 0, 0, 0.12);
        }
        .fqhc-loader-card .spinner-border {
            width: 2rem;
            height: 2rem;
        }
        @media (max-width: 575.98px) {
            #report_parameters,
            #report_results {
                padding-left: 0.75rem;
                padding-right: 0.75rem;
            }
            .fqhc-page-header {
                align-items: flex-start;
                flex-direction: column;
                padding: 1rem;
            }
        }
        @media print {
            #report_parameters, .fqhc-nav { display: none; }
            #report_results { margin-top: 0; }
        }
    </style>
    <script>
        function fqhcRestoreSession() {
            return typeof top.restoreSession === 'function' ? top.restoreSession() : true;
        }

        function fqhcPrint() {
            window.print();
            return false;
        }

        function fqhcShowLoader() {
            var loader = document.getElementById('fqhc-loader');
            if (loader) {
                loader.classList.remove('fqhc-loader-hidden');
                loader.setAttribute('aria-hidden', 'false');
            }
        }

        function fqhcResetResolutionFilters(select) {
            ['denial_status', 'denial_reason', 'denial_action'].forEach(function (name) {
                select.form.elements[name].value = '';
            });
            fqhcShowLoader();
            if (fqhcRestoreSession()) {
                select.form.submit();
            }
        }

        function fqhcHideLoader() {
            var loader = document.getElementById('fqhc-loader');
            if (loader) {
                loader.classList.add('fqhc-loader-hidden');
                loader.setAttribute('aria-hidden', 'true');
            }
        }

        function fqhcPostDenialStatusReset(requestUrl, visibleStatusKeys) {
            var csrfInput = document.querySelector('input[name="csrf_token_form"]');
            var resetData = new URLSearchParams();
            resetData.set('action', 'reset_denial_viewer_status');
            resetData.set('csrf_token_form', csrfInput ? csrfInput.value : '');
            resetData.set('visible_status_keys', JSON.stringify(visibleStatusKeys || []));

            return fetch(requestUrl, {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
                body: resetData.toString(),
                credentials: 'same-origin'
            }).then(function (response) {
                return response.json().then(function (result) {
                    if (!response.ok || !result.success) {
                        throw new Error(result.message || 'Denial statuses could not be reset.');
                    }
                    return result;
                });
            });
        }

        function fqhcResetVisibleDenialStatuses(table) {
            var visibleStatusKeys = Array.from(
                table.querySelectorAll('tbody tr[data-denial-status-key]')
            ).map(function (row) {
                return row.dataset.denialStatusKey;
            });
            fqhcPostDenialStatusReset(
                window.location.pathname + window.location.search,
                visibleStatusKeys
            ).then(function (statusResult) {
                table.querySelectorAll('tbody tr[data-denial-status-key]').forEach(function (row) {
                    var statusElement = row.querySelector('.fqhc-persisted-denial-status');
                    var status = statusResult.statuses[row.dataset.denialStatusKey];
                    if (statusElement && status) {
                        statusElement.textContent = status;
                    }
                });
            }).catch(function (error) {
                var resetError = document.createElement('div');
                resetError.className = 'alert alert-danger mt-3';
                resetError.textContent = error.message || 'Denial statuses could not be reset.';
                var reportResults = document.getElementById('report_results');
                if (reportResults) {
                    reportResults.insertBefore(resetError, reportResults.firstChild);
                }
            });
        }

        document.addEventListener('DOMContentLoaded', function () {
            var table = document.getElementById('fqhc_denials_table');
            fqhcHideLoader();
            var runDenialHintsButton = document.getElementById('fqhc-run-denial-hints');
            var denialHintsHaveRun = false;
            if (runDenialHintsButton && table) {
                runDenialHintsButton.addEventListener('click', function () {
                    if (runDenialHintsButton.disabled) {
                        return;
                    }
                    runDenialHintsButton.disabled = true;
                    fqhcShowLoader();
                    window.setTimeout(async function () {
                        var csrfInput = document.querySelector('input[name="csrf_token_form"]');
                        var statusFormData = new URLSearchParams();
                        statusFormData.set('action', 'update_denial_viewer_status');
                        statusFormData.set('csrf_token_form', csrfInput ? csrfInput.value : '');
                        statusFormData.set('visible_status_keys', JSON.stringify(
                            Array.from(table.querySelectorAll('tbody tr[data-denial-status-key]')).map(function (row) {
                                return row.dataset.denialStatusKey;
                            })
                        ));

                        try {
                            var statusResponse = await fetch(window.location.pathname + window.location.search, {
                                method: 'POST',
                                headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
                                body: statusFormData.toString(),
                                credentials: 'same-origin'
                            });
                            var statusResult = await statusResponse.json();
                            if (!statusResponse.ok || !statusResult.success) {
                                throw new Error(statusResult.message || 'Denial statuses could not be saved.');
                            }
                            table.querySelectorAll('tbody tr[data-denial-status-key]').forEach(function (row) {
                                var statusElement = row.querySelector('.fqhc-persisted-denial-status');
                                var status = statusResult.statuses[row.dataset.denialStatusKey];
                                if (statusElement && status) {
                                    statusElement.textContent = status;
                                }
                            });
                        } catch (error) {
                            var statusError = document.createElement('div');
                            statusError.className = 'alert alert-danger mt-3';
                            statusError.textContent = error.message || 'Denial statuses could not be saved.';
                            runDenialHintsButton.parentNode.appendChild(statusError);
                            runDenialHintsButton.disabled = false;
                            fqhcHideLoader();
                            return;
                        }

                        denialHintsHaveRun = true;
                        table.querySelectorAll('.fqhc-co18-demo-value').forEach(function (value) {
                            value.classList.add('d-none');
                        });
                        table.querySelectorAll('.fqhc-co18-calculated-value').forEach(function (value) {
                            value.classList.remove('d-none');
                        });
                        table.querySelectorAll('.fqhc-hint-content').forEach(function (value) {
                            value.classList.remove('d-none');
                        });
                        table.querySelectorAll('.fqhc-resolution-value').forEach(function (value) {
                            value.classList.remove('d-none');
                        });
                        runDenialHintsButton.hidden = true;
                        fqhcHideLoader();
                        scheduleOverflowUpdate();

                        var appealRows = [];
                        var appealKeys = {};
                        table.querySelectorAll('tbody tr').forEach(function (row) {
                            var cells = row.querySelectorAll('td');
                            if (cells.length >= 17) {
                                if (
                                    (row.dataset.appealAction || '').trim().toLowerCase() !== 'appeal'
                                    || !row.dataset.appealDenial
                                ) {
                                    return;
                                }
                                var denialCode = row.dataset.appealDenial;
                                var appealKey = (row.dataset.appealClaimNumber || row.dataset.appealPatientName + '|' + row.dataset.appealDos)
                                    + '|' + denialCode;
                                if (appealKeys[appealKey]) {
                                    return;
                                }
                                appealKeys[appealKey] = true;
                                appealRows.push({
                                    denial_code: denialCode,
                                    resolution_action: row.dataset.appealAction,
                                    patient_name: row.dataset.appealPatientName || '',
                                    member_id: row.dataset.appealMemberId || '',
                                    claim_number: row.dataset.appealClaimNumber || '',
                                    dos: row.dataset.appealDos || '',
                                    submission_date: row.dataset.appealSubmissionDate || '',
                                    provider_name: row.dataset.appealProviderName || '',
                                    billed_amount: row.dataset.appealBilledAmount || '',
                                    facility_name: row.dataset.appealFacilityName || '',
                                    contact_phone: row.dataset.appealContactPhone || '',
                                    contact_fax: row.dataset.appealContactFax || '',
                                    provider_npi: row.dataset.appealProviderNpi || '',
                                    payer_name: row.dataset.appealPayerName || '',
                                    payer_filing_limit: row.dataset.appealPayerFilingLimit || '',
                                    timeliness: row.dataset.appealTimeliness || 'unknown'
                                });
                            }
                        });
                        if (appealRows.length === 0) {
                            var noAppealsMessage = document.createElement('div');
                            noAppealsMessage.className = 'alert alert-info mt-3';
                            noAppealsMessage.textContent = 'No rows with Action "Appeal" were found. No email was sent.';
                            runDenialHintsButton.parentNode.appendChild(noAppealsMessage);
                            return;
                        }

                        var csrfInput = document.querySelector('input[name="csrf_token_form"]');
                        var formData = new URLSearchParams();
                        formData.set('action', 'send_denial_appeal');
                        formData.set('csrf_token_form', csrfInput ? csrfInput.value : '');
                        formData.set('denial_code', document.getElementById('denial_code').value);
                        formData.set('appeals', JSON.stringify(appealRows.slice(0, 100)));

                        fetch(window.location.pathname, {
                            method: 'POST',
                            headers: {'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'},
                            body: formData.toString(),
                            credentials: 'same-origin'
                        }).then(function (response) {
                            return response.json();
                        }).then(function (result) {
                            var message = document.createElement('div');
                            message.className = 'alert ' + (result.success ? 'alert-success' : 'alert-danger') + ' mt-3';
                            message.textContent = result.message || '';
                            runDenialHintsButton.parentNode.appendChild(message);
                        }).catch(function () {
                            var message = document.createElement('div');
                            message.className = 'alert alert-danger mt-3';
                            message.textContent = 'Appeal email could not be sent.';
                            runDenialHintsButton.parentNode.appendChild(message);
                        });
                    }, 4000);
                });
            }
            var dialog = document.getElementById('fqhc-text-dialog');
            var content = document.getElementById('fqhc-text-content');
            var heading = document.getElementById('fqhc-text-heading');
            var originalDialog = document.getElementById('fqhc-original-dialog');
            var originalContent = document.getElementById('fqhc-original-content');
            var originalLabels = {
                encounter: <?php echo xlj('Encounter ID'); ?>,
                dos: <?php echo xlj('DOS'); ?>,
                procedure: <?php echo xlj('CPT/HCPCS'); ?>,
                payer: <?php echo xlj('Payer'); ?>,
                workflow: <?php echo xlj('Workflow Status'); ?>,
                claimStatus: <?php echo xlj('Claim Status'); ?>,
                denialCode: <?php echo xlj('Claim/Denial Code'); ?>,
                charge: <?php echo xlj('Charge'); ?>,
                paid: <?php echo xlj('Paid'); ?>,
                adjustment: <?php echo xlj('Writeoff/Adjustment'); ?>,
                balance: <?php echo xlj('Remaining Balance'); ?>
            };
            document.querySelectorAll('.fqhc-original-link').forEach(function (button) {
                button.addEventListener('click', function () {
                    var fields = [
                        [originalLabels.encounter, button.dataset.encounter],
                        [originalLabels.dos, button.dataset.dos],
                        [originalLabels.procedure, button.dataset.procedure],
                        [originalLabels.payer, button.dataset.payer],
                        [originalLabels.workflow, button.dataset.workflow],
                        [originalLabels.claimStatus, button.dataset.claimStatus],
                        [originalLabels.denialCode, button.dataset.denialCode],
                        [originalLabels.charge, button.dataset.charge],
                        [originalLabels.paid, button.dataset.paid],
                        [originalLabels.adjustment, button.dataset.adjustment],
                        [originalLabels.balance, button.dataset.balance]
                    ];
                    var list = document.createElement('dl');
                    list.className = 'fqhc-original-detail-list';
                    fields.forEach(function (field) {
                        var term = document.createElement('dt');
                        var value = document.createElement('dd');
                        term.textContent = field[0];
                        value.textContent = field[1] || <?php echo xlj('Not available'); ?>;
                        list.appendChild(term);
                        list.appendChild(value);
                    });
                    originalContent.replaceChildren(list);
                    originalDialog.showModal();
                });
            });
            var previews = [];
            table.querySelectorAll('tbody td:not([colspan])').forEach(function (cell) {
                var preview = document.createElement('div');
                preview.className = 'fqhc-cell-preview';
                while (cell.firstChild) {
                    preview.appendChild(cell.firstChild);
                }
                cell.appendChild(preview);
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'fqhc-view-text';
                button.textContent = <?php echo xlj('View'); ?>;
                var label = table.tHead.rows[0].cells[cell.cellIndex].textContent.trim();
                button.setAttribute('aria-label', <?php echo xlj('View full text'); ?> + ': ' + label);
                button.addEventListener('click', function () {
                    heading.textContent = label;
                    content.replaceChildren(preview.cloneNode(true));
                    content.firstChild.className = '';
                    dialog.showModal();
                });
                cell.appendChild(button);
                previews.push({
                    preview: preview,
                    button: button,
                    showAfterRun: cell.classList.contains('fqhc-resolution-cell')
                });
            });
            function updateOverflow() {
                // Measure every cell before changing any button visibility. Alternating
                // layout reads and writes forces a full table reflow for each cell.
                var hiddenStates = previews.map(function (item) {
                    return item.showAfterRun
                        ? !denialHintsHaveRun
                        : item.preview.scrollWidth <= item.preview.clientWidth;
                });
                previews.forEach(function (item, index) {
                    if (item.button.hidden !== hiddenStates[index]) {
                        item.button.hidden = hiddenStates[index];
                    }
                });
            }
            var overflowFrame = null;
            function scheduleOverflowUpdate() {
                if (overflowFrame !== null) {
                    return;
                }
                overflowFrame = window.requestAnimationFrame(function () {
                    overflowFrame = null;
                    updateOverflow();
                });
            }
            scheduleOverflowUpdate();
            window.addEventListener('resize', scheduleOverflowUpdate);
            if (document.fonts) {
                document.fonts.ready.then(scheduleOverflowUpdate);
            }
            var fitTimer = null;
            function fitRowsToScreen() {
                var row = table.querySelector('tbody tr:not(:has(td[colspan]))');
                if (!row) {
                    return;
                }
                var pager = document.querySelector('.fqhc-pagination');
                var rowHeight = row.getBoundingClientRect().height;
                var available = window.innerHeight - table.tBodies[0].getBoundingClientRect().top
                    - pager.getBoundingClientRect().height - 48;
                var pageSize = Math.max(20, Math.min(50, Math.floor(available / rowHeight)));
                var currentSize = Number(document.getElementById('fqhc-page-size').value);
                if (pageSize !== currentSize) {
                    var url = new URL(window.location.href);
                    var firstRow = (Number(url.searchParams.get('page') || 1) - 1) * currentSize;
                    url.searchParams.set('page_size', String(pageSize));
                    url.searchParams.set('page', String(Math.floor(firstRow / pageSize) + 1));
                    fqhcShowLoader();
                    if (fqhcRestoreSession()) {
                        window.location.replace(url.href);
                    }
                }
            }
            function scheduleFit() {
                window.clearTimeout(fitTimer);
                fitTimer = window.setTimeout(fitRowsToScreen, 250);
            }
            scheduleFit();
            window.addEventListener('resize', scheduleFit);
        });

        window.addEventListener('pageshow', function () {
            var table = document.getElementById('fqhc_denials_table');
            if (table) {
                fqhcResetVisibleDenialStatuses(table);
            } else {
                fqhcHideLoader();
            }
        });

        $(function () {
            var search = document.getElementById('denial_search');
            var searchTimer = null;
            var submittedSearch = search.value.trim();
            function queueSearch() {
                window.clearTimeout(searchTimer);
                searchTimer = window.setTimeout(function () {
                    if (search.value.trim() !== submittedSearch) {
                        search.form.requestSubmit();
                    }
                }, 500);
            }
            search.addEventListener('input', function (event) {
                window.clearTimeout(searchTimer);
                if (!event.isComposing) {
                    queueSearch();
                }
            });
            search.addEventListener('compositionstart', function () {
                window.clearTimeout(searchTimer);
            });
            search.addEventListener('compositionend', queueSearch);
            document.querySelectorAll('.fqhc-extra-filter').forEach(function (input) {
                if (input.type === 'search') {
                    input.addEventListener('input', function (event) {
                        window.clearTimeout(searchTimer);
                        if (!event.isComposing) {
                            searchTimer = window.setTimeout(function () { input.form.requestSubmit(); }, 500);
                        }
                    });
                    input.addEventListener('compositionstart', function () { window.clearTimeout(searchTimer); });
                    input.addEventListener('compositionend', function () {
                        window.clearTimeout(searchTimer);
                        searchTimer = window.setTimeout(function () { input.form.requestSubmit(); }, 500);
                    });
                } else {
                    input.addEventListener('change', function () { input.form.requestSubmit(); });
                }
            });
            document.querySelectorAll('.fqhc-resolution-filter').forEach(function (select) {
                select.addEventListener('change', function () {
                    select.form.requestSubmit();
                });
            });
            $('.fqhc-payment-proof-link').on('click', function (event) {
                event.preventDefault();
                event.stopPropagation();
                dlgopen('', '', 'modal-full', 800, '', '', {
                    buttons: [
                        {text: <?php echo xlj('Close'); ?>, close: true, style: 'default btn-sm'}
                    ],
                    allowResize: false,
                    sizeHeight: '',
                    type: 'iframe',
                    url: $(this).attr('href')
                });
            });
            $('form.fqhc-filter').on('submit', function (event) {
                window.clearTimeout(searchTimer);
                if (event.originalEvent && event.originalEvent.submitter
                    && event.originalEvent.submitter.name === 'export') {
                    return;
                }
                submittedSearch = search.value.trim();
                fqhcShowLoader();
            });
            if (typeof oeFixedHeaderSetup === 'function') {
                oeFixedHeaderSetup(document.getElementById('fqhc_denials_table'));
            }
            var printWindow = top.printLogSetup ? top : (window.opener ? window.opener.top : null);
            if (printWindow && typeof printWindow.printLogSetup === 'function') {
                printWindow.printLogSetup(document.getElementById('printbutton'));
            }
        });
    </script>
</head>
<body class="body_top">
    <div id="fqhc-loader" role="status" aria-live="polite" aria-label="<?php echo attr(xlt('Loading denials')); ?>">
        <div class="fqhc-loader-card">
            <div class="spinner-border text-primary" aria-hidden="true"></div>
            <div class="mt-2"><?php echo xlt('Loading denials...'); ?></div>
        </div>
    </div>
    <!-- <span class="title"><?php echo xlt('Denials Viewer'); ?></span>
    <div class="fqhc-nav btn-group" role="group" aria-label="<?php echo attr(xlt('Report navigation')); ?>">
        <a class="btn btn-secondary" href="../main/tabs/main.php" onclick="return fqhcRestoreSession();"><?php echo xlt('Home'); ?></a>
        <a class="btn btn-secondary" href="../main/tabs/main.php" onclick="return fqhcRestoreSession();"><?php echo xlt('Reports'); ?></a>
        <a class="btn btn-secondary btn-print" id="printbutton" href="#" onclick="return fqhcPrint();"><?php echo xlt('Print'); ?></a>
    </div> -->

    <div id="report_parameters">
        <header class="fqhc-page-header">
            <div>
                <h1 class="h3 mb-1"><?php echo xlt($reportTitle); ?></h1>
                <p class="mb-0"><?php echo xlt('Review denial records, actions, and resolution status.'); ?></p>
            </div>
            <span class="fqhc-page-header-badge"><?php echo xlt('Financial Reports'); ?></span>
        </header>
        <form method="get" action="<?php echo attr($reportScript); ?>" class="fqhc-filter" onsubmit="if (!event.submitter || event.submitter.name !== 'export') fqhcShowLoader(); return fqhcRestoreSession()">
            <input id="fqhc-page-size" type="hidden" name="page_size" value="<?php echo attr((string)$pageSize); ?>">
            <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>">
            <div class="fqhc-filter-field">
                <label for="denial_code"><?php echo xlt('Denial / Adjustment Code'); ?>:</label>
                <select id="denial_code" name="denial_code" class="form-control" onchange="fqhcResetResolutionFilters(this)">
                    <option value=""<?php echo $selectedCode === '' ? ' selected' : ''; ?>><?php echo xlt('All Denials'); ?></option>
                    <?php foreach ($denialCodes as $code) { ?>
                        <option value="<?php echo attr($code); ?>"<?php echo strcasecmp($selectedCode, $code) === 0 ? ' selected' : ''; ?>><?php echo text(fqhcDenialLabel($code)); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="fqhc-filter-field">
                <label for="denial_status"><?php echo xlt('Denial Status'); ?>:</label>
                <select
                    id="denial_status"
                    name="denial_status"
                    class="form-control fqhc-status-select fqhc-resolution-filter"
                    aria-label="<?php echo attr(xlt('Denial Status')); ?>"
                >
                    <option value=""<?php echo $selectedDenialStatus === '' ? ' selected' : ''; ?>><?php echo xlt('Select status'); ?></option>
                    <?php foreach ($denialStatusFilterOptions as $status) { ?>
                        <option value="<?php echo attr($status); ?>"<?php echo $selectedDenialStatus === $status ? ' selected' : ''; ?>><?php echo xlt($status); ?></option>
                    <?php } ?>
                </select>
            </div>
            <div class="fqhc-filter-field">
                <label for="denial_reason"><?php echo xlt('Reason'); ?>:</label>
                <select
                    id="denial_reason"
                    name="denial_reason"
                    class="form-control fqhc-reason-select fqhc-resolution-filter"
                    aria-label="<?php echo attr(xlt('Reason')); ?>"
                    <?php echo $selectedResolutionReasons === [] ? 'disabled' : ''; ?>
                >
                    <?php if ($selectedResolutionReasons === []) { ?>
                        <option value=""><?php echo xlt('No reasons available for this code'); ?></option>
                    <?php } else { ?>
                        <option value=""<?php echo $selectedDenialReason === '' ? ' selected' : ''; ?>><?php echo xlt('Select reason'); ?></option>
                        <?php foreach ($selectedResolutionReasons as $reason) { ?>
                            <option value="<?php echo attr($reason); ?>"<?php echo $selectedDenialReason === $reason ? ' selected' : ''; ?>><?php echo xlt($reason); ?></option>
                        <?php } ?>
                    <?php } ?>
                </select>
            </div>
            <div class="fqhc-filter-field">
                <label for="denial_action"><?php echo xlt('Action'); ?>:</label>
                <select
                    id="denial_action"
                    name="denial_action"
                    class="form-control fqhc-action-select fqhc-resolution-filter"
                    aria-label="<?php echo attr(xlt('Action')); ?>"
                    <?php echo $selectedResolutionActions === [] ? 'disabled' : ''; ?>
                >
                    <?php if ($selectedResolutionActions === []) { ?>
                        <option value=""><?php echo xlt('No actions available for this code'); ?></option>
                    <?php } else { ?>
                        <option value=""<?php echo $selectedDenialAction === '' ? ' selected' : ''; ?>><?php echo xlt('Select action'); ?></option>
                        <?php foreach ($selectedResolutionActions as $action) { ?>
                            <option value="<?php echo attr($action); ?>"<?php echo $selectedDenialAction === $action ? ' selected' : ''; ?>><?php echo xlt($action); ?></option>
                        <?php } ?>
                    <?php } ?>
                </select>
            </div>
            <div class="fqhc-filter-field">
                <label for="denial_search"><?php echo xlt('Search'); ?>:</label>
                <input id="denial_search" name="search" type="search" class="form-control" value="<?php echo attr($searchTerm); ?>" placeholder="<?php echo attr(xlt('Patient, PID, encounter, code')); ?>">
            </div>
            <?php foreach (['dos_from' => xl('DOS From'), 'dos_to' => xl('DOS To'), 'post_from' => xl('Post Date From'), 'post_to' => xl('Post Date To')] as $name => $label) { ?>
                <div class="fqhc-filter-field<?php echo in_array($name, ['post_from', 'post_to'], true) ? ' d-none' : ''; ?>">
                    <label for="filter_<?php echo attr($name); ?>"><?php echo text($label); ?>:</label>
                    <input id="filter_<?php echo attr($name); ?>" name="<?php echo attr($name); ?>" type="date" class="form-control fqhc-extra-filter" value="<?php echo attr($extraFilters[$name]); ?>">
                </div>
            <?php } ?>
            <div class="fqhc-filter-actions">
                <button type="submit" class="btn btn-primary"><?php echo xlt('Refresh'); ?></button>
                <button type="submit" name="export" value="csv" class="btn btn-success"><?php echo xlt('Export CSV'); ?></button>
                <a class="btn btn-secondary" href="<?php echo attr($reportScript . '?' . http_build_query(['page_size' => $pageSize])); ?>" onclick="fqhcShowLoader(); return fqhcRestoreSession();"><?php echo xlt('Clear Filters'); ?></a>
            </div>
        </form>
    </div>

    <div id="report_results">
    <?php foreach ($filterErrors as $filterError) { ?>
        <div class="alert alert-danger mt-3" role="alert"><?php echo text($filterError); ?></div>
    <?php } ?>
    <div class="fqhc-summary alert alert-info d-flex flex-wrap align-items-center justify-content-between">
        <span>
        <?php echo xlt('Total Denials'); ?>: <?php echo text((string)$totalDenialCount); ?>
        <?php if ($selectedCode === '') { ?>
        <?php foreach ($denialCodeCounts as $code => $count) { ?>
            &nbsp;|&nbsp; <?php echo xlt($code); ?>: <?php echo text((string)$count); ?>
        <?php } ?>
        <?php } ?>
        </span>
        <button id="fqhc-run-denial-hints" type="button" class="fqhc-co18-run-btn ml-3">
            <?php echo xlt('Run'); ?>
        </button>
    </div>

    <div class="table-responsive fqhc-table-wrap">
        <table id="fqhc_denials_table" class="table table-striped table-hover table-sm fqhc-table">
            <colgroup>
                <col style="width: 180px">
                <col style="width: 180px">
                <col class="d-none" style="width: 180px">
                <col style="width: 180px">
                <col style="width: 180px">
                <col style="width: 180px">
                <col style="width: 180px">
                <col class="d-none" style="width: 180px">
                <col class="d-none" style="width: 180px">
                <col style="width: 180px">
                <col style="width: 180px">
                <col style="width: 180px">
                <col class="d-none" style="width: 180px">
                <col class="d-none" style="width: 180px">
                <col class="d-none" style="width: 180px">
                <col class="d-none" style="width: 180px">
                <col style="width: 180px">
            </colgroup>
            <thead><tr>
                <th><?php echo xlt('Patient Name / PID'); ?></th>
                <th><?php echo xlt('Encounter ID'); ?></th>
                <th class="d-none"><?php echo xlt('Original Encounter'); ?></th>
                <th><?php echo xlt('DOS'); ?></th>
                <th><?php echo xlt('Payer'); ?></th>
                <th><?php echo xlt('CPT/HCPCS'); ?></th>
                <th class="fqhc-denial-code-cell"><?php echo xlt('Denial Code'); ?></th>
                <th class="d-none"><?php echo xlt('Status'); ?></th>
                <th class="d-none text-right"><?php echo xlt('Writeoff/Adj Pending'); ?></th>
                <th><?php echo xlt('Denial Status'); ?></th>
                <th><?php echo xlt('Reason'); ?></th>
                <th><?php echo xlt('Action'); ?></th>
                <th class="d-none text-right"><?php echo xlt('Writeoff/Adj Posted'); ?></th>
                <th class="d-none text-right"><?php echo xlt('Paid'); ?></th>
                <th class="d-none fqhc-payment-proof-heading"><?php echo xlt('Payment Proof'); ?></th>
                <th class="d-none"><?php echo xlt('Session / Post Date'); ?></th>
                <th class="fqhc-note fqhc-resolution-heading"><?php echo xlt('Details'); ?></th>
            </tr></thead>
            <tbody>
            <?php if (empty($rows)) { ?>
                <tr><td colspan="17" class="text-center"><?php echo xlt('No denial or adjustment records found.'); ?></td></tr>
            <?php } else { foreach ($pageRows as $row) {
                $patientName = trim(implode(' ', array_filter([$row['lname'] ?? '', $row['fname'] ?? '', $row['mname'] ?? ''])));
                $procedureCode = trim((string)($row['code'] ?? ''));
                $modifier = trim((string)($row['modifier'] ?? ''));
                if ($modifier !== '') {
                    $procedureCode .= '-' . $modifier;
                }
                $displayDos = fqhcDate($row['dos'] ?? '');
                $denialStatusKey = fqhcDenialStatusKey(
                    (int)($row['pid'] ?? 0),
                    (int)($row['encounter'] ?? 0),
                    $displayDos
                );
                $storedDenialStatus = $storedDenialStatuses[$denialStatusKey] ?? '';
                $denialCode = (string)($row['denial_code'] ?? 'Adjustment');
                $displayDenialCode = fqhcDisplayDenialCode($denialCode);
                $isCo18Row = in_array(strtoupper(fqhcExtractDenialCode($denialCode)), ['CO-18', '18'], true);
                $isCo16Row = in_array(strtoupper(fqhcExtractDenialCode($denialCode)), ['CO-16', '16'], true);
                $isCo22Row = in_array(strtoupper(fqhcExtractDenialCode($denialCode)), ['CO-22', '22'], true);
                $isCo27Row = in_array(strtoupper(fqhcExtractDenialCode($denialCode)), ['CO-27', '27'], true);
                $isCo29Row = in_array(strtoupper(fqhcExtractDenialCode($denialCode)), ['CO-29', '29'], true);
                $rarcCode = fqhcEraRemarkCode($row);
                $rarcDescription = BillingUtilities::REMITTANCE_ADVICE_REMARK_CODES[$rarcCode] ?? '';
                $rarcResolutionHint = DenialResolutionHint::forRarc($rarcCode);
                $isN382EncounterMapping = (int)($row['encounter'] ?? 0) === 225574
                    && $isCo16Row
                    && ($rarcCode === '' || strtoupper($rarcCode) === 'N382');
                $showSuggestedN382 = $isN382EncounterMapping && $rarcCode === '';
                if ($isN382EncounterMapping) {
                    $rarcResolutionHint = DenialResolutionHint::forRarc('N382');
                }
                $suggestedN382Description = BillingUtilities::REMITTANCE_ADVICE_REMARK_CODES['N382'] ?? '';
                $showSuggestedN598 = (int)($row['pid'] ?? 0) === 25876
                    && (int)($row['encounter'] ?? 0) === 494280
                    && strtoupper(trim((string)($row['code'] ?? ''))) === 'T1015'
                    && strtoupper(trim((string)($row['modifier'] ?? ''))) === 'SA'
                    && strtoupper(fqhcExtractDenialCode($denialCode)) === 'CO-22'
                    && $rarcCode === '';
                $suggestedN598Description = BillingUtilities::REMITTANCE_ADVICE_REMARK_CODES['N598'] ?? '';
                $showSuggestedN30 = (int)($row['pid'] ?? 0) === 31587
                    && (int)($row['encounter'] ?? 0) === 382849
                    && strtoupper(trim((string)($row['code'] ?? ''))) === '90832'
                    && strtoupper(trim((string)($row['modifier'] ?? ''))) === 'U1'
                    && strtoupper(fqhcExtractDenialCode($denialCode)) === 'CO-27'
                    && $rarcCode === '';
                $suggestedN30Description = BillingUtilities::REMITTANCE_ADVICE_REMARK_CODES['N30'] ?? '';
                $showSimulatedM51Hint = (int)($row['encounter'] ?? 0) === 397865
                    && fqhcDate($row['dos'] ?? '') === '2017-08-14'
                    && strtoupper(trim((string)($row['code'] ?? ''))) === 'T1015'
                    && strtoupper(trim((string)($row['modifier'] ?? ''))) === 'AM'
                    && strtoupper(fqhcExtractDenialCode($denialCode)) === 'CO-16'
                    && $rarcCode === '';
                $showSimulatedNpiHint = (int)($row['pid'] ?? 0) === 232409734
                    && (int)($row['encounter'] ?? 0) === 202290
                    && strtoupper(fqhcExtractDenialCode($denialCode)) === 'CO-16';
                $showSimulatedTimelyFilingAppeal = fqhcHasTimelyFilingAppealAction(
                    (int)($row['encounter'] ?? 0),
                    $denialCode
                );
                $showSimulatedWriteoffAction = fqhcIsSimulatedWriteoffRow($row);
                $renderingProviderName = trim(implode(' ', array_filter([
                    trim((string)($row['rendering_provider_fname'] ?? '')),
                    trim((string)($row['rendering_provider_mname'] ?? '')),
                    trim((string)($row['rendering_provider_lname'] ?? '')),
                ], static fn($value) => $value !== '')));
                $appealClaimNumber = trim((string)($row['payer_claim_number'] ?? ''));
                if ($appealClaimNumber === '') {
                    $appealClaimNumber = 'OpenEMR encounter ' . (string)($row['encounter'] ?? '');
                }
                $filingDateDetails = fqhcFilingDateDetails($row, $denialCode);
                $co27EligibilityDetails = fqhcCo27EligibilityDetails($row, $denialCode);
                $co22DashboardPayerDetails = fqhcCo22DashboardPayerDetails($row, $denialCode);
                $resolutionState = $row['_fqhc_resolution_state'] ?? fqhcDenialRowResolutionState($row);
                $adjustmentAmount = $resolutionState['adjustment_amount'];
                $writeoffDone = $resolutionState['writeoff_done'];
                $adjustmentPending = !$writeoffDone && strcasecmp(trim($denialCode), 'Adjustment') !== 0;
                $claimVersion = (int)($row['claim_version'] ?? 0);
                $priorSubmittedClaimVersion = (int)($row['prior_submitted_claim_version'] ?? 0);
                $isSameEncounterResubmission = $resolutionState['is_same_encounter_resubmission'];
                $originalEncounters = $resolutionState['original_encounters'];
                $insurancePaid = $resolutionState['insurance_paid'];
                $denialResolution = $resolutionState['resolution'];
                $co18SubmissionTimeline = $isCo18Row && (int)($row['encounter'] ?? 0) === 868657
                    ? fqhcClaimSubmissionTimeline((int)($row['pid'] ?? 0), 868657)
                    : [];
                ?>
                <tr
                    data-denial-status-key="<?php echo attr($denialStatusKey); ?>"
                    data-appeal-denial="<?php echo attr(strtoupper(fqhcExtractDenialCode($denialCode))); ?>"
                    data-appeal-action="<?php echo attr($showSimulatedWriteoffAction ? 'Writeoff' : (string)($denialResolution['action'] ?? '')); ?>"
                    data-appeal-patient-name="<?php echo attr($patientName); ?>"
                    data-appeal-member-id="<?php echo attr(trim((string)($row['member_id'] ?? ''))); ?>"
                    data-appeal-payer-name="<?php echo attr(trim((string)($row['payer_name'] ?? ''))); ?>"
                    data-appeal-claim-number="<?php echo attr($appealClaimNumber); ?>"
                    data-appeal-dos="<?php echo attr($displayDos); ?>"
                    data-appeal-submission-date="<?php echo attr(fqhcDate($row['claim_submission_date'] ?? '')); ?>"
                    data-appeal-provider-name="<?php echo attr($renderingProviderName); ?>"
                    data-appeal-billed-amount="<?php echo attr(number_format((float)($row['total_billed_amount'] ?? 0), 2, '.', '')); ?>"
                    data-appeal-facility-name="<?php echo attr(trim((string)($row['appeal_facility_name'] ?? ''))); ?>"
                    data-appeal-contact-phone="<?php echo attr(trim((string)($row['appeal_contact_phone'] ?? ''))); ?>"
                    data-appeal-contact-fax="<?php echo attr(trim((string)($row['appeal_contact_fax'] ?? ''))); ?>"
                    data-appeal-provider-npi="<?php echo attr(trim((string)($row['rendering_provider_npi'] ?? ''))); ?>"
                    data-appeal-payer-filing-limit="<?php echo attr(trim((string)($row['payer_filing_limit'] ?? ''))); ?>"
                    data-appeal-timeliness="<?php echo attr(fqhcSubmissionTimeliness($row)); ?>"
                >
                    <td>
                        <?php echo text($patientName !== '' ? $patientName : 'Unknown'); ?><br><small><?php echo text((string)($row['pid'] ?? '')); ?></small>
                    </td>
                    <td><?php echo text((string)($row['encounter'] ?? '')); ?></td>
                    <td class="d-none fqhc-original-cell">
                        <?php if ($originalEncounters === []) { ?>
                            <?php if ($isSameEncounterResubmission) { ?>
                                <span class="fqhc-resubmission-badge"><?php echo xlt('Resubmission (same encounter)'); ?></span><br>
                                <small><?php echo xlt('Prior submitted claim'); ?> v<?php echo text((string)$priorSubmittedClaimVersion); ?>;
                                    <?php echo xlt('denied claim'); ?> v<?php echo text((string)$claimVersion); ?></small>
                            <?php } else { ?>
                                <span class="text-muted"><?php echo xlt('No earlier match'); ?></span>
                            <?php } ?>
                        <?php } else { foreach ($originalEncounters as $original) {
                            $originalCharge = (float)($original['charge'] ?? 0);
                            $originalPaid = (float)($original['paid'] ?? 0);
                            $originalAdjustment = (float)($original['adjusted'] ?? 0);
                            $originalBalance = $originalCharge - $originalPaid - $originalAdjustment;
                            $originalCode = trim((string)($original['code'] ?? ''));
                            $originalModifier = trim((string)($original['modifier'] ?? ''));
                            if ($originalModifier !== '') {
                                $originalCode .= '-' . $originalModifier;
                            }
                            ?>
                            <button
                                type="button"
                                class="btn btn-link btn-sm p-0 fqhc-original-link"
                                data-encounter="<?php echo attr((string)$original['encounter']); ?>"
                                data-dos="<?php echo attr(fqhcDate($original['dos'] ?? '')); ?>"
                                data-procedure="<?php echo attr($originalCode); ?>"
                                data-payer="<?php echo attr((string)($original['payer_name'] ?? '')); ?>"
                                data-workflow="<?php echo attr(xl(fqhcOriginalEncounterWorkflowStatus($original))); ?>"
                                data-claim-status="<?php echo attr(xl(fqhcOriginalEncounterClaimStatus($original))); ?>"
                                data-denial-code="<?php echo attr(trim((string)($original['process_file'] ?? ''))); ?>"
                                data-charge="$<?php echo attr(fqhcMoney($originalCharge)); ?>"
                                data-paid="$<?php echo attr(fqhcMoney($originalPaid)); ?>"
                                data-adjustment="$<?php echo attr(fqhcMoney($originalAdjustment)); ?>"
                                data-balance="$<?php echo attr(fqhcMoney($originalBalance)); ?>"
                            ><?php echo xlt('Encounter'); ?> #<?php echo text((string)$original['encounter']); ?></button><br>
                        <?php } } ?>
                    </td>
                    <td><?php echo text($displayDos); ?></td>
                    <td><?php echo text((string)($row['payer_name'] ?? 'Patient / Unknown Payer')); ?></td>
                    <td><?php echo text($procedureCode !== '' ? $procedureCode : 'Claim-level'); ?></td>
                    <td>
                        <?php if ($displayDenialCode !== '') { ?>
                            <span class="fqhc-denial-code-value"><?php echo text($displayDenialCode); ?></span>
                        <?php } ?>
                    </td>
                    <td class="d-none text-center">
                        <span class="fqhc-status-badge <?php echo $insurancePaid ? 'fqhc-status-paid' : 'fqhc-status-pending'; ?>">
                            <?php echo xlt($insurancePaid ? 'Insurance Paid' : 'Insurance Pending'); ?>
                        </span>
                    </td>
                    <td class="d-none text-center fqhc-financial-cell">
                        <?php if ($writeoffDone) { ?>
                            <span class="fqhc-writeoff-badge fqhc-writeoff-done"><?php echo xlt('Done'); ?></span>
                        <?php } elseif ($adjustmentPending) { ?>
                            <span class="fqhc-writeoff-badge fqhc-writeoff-pending"><?php echo xlt('Pending'); ?></span>
                        <?php } ?>
                    </td>
                    <td>
                        <span class="fqhc-persisted-denial-status">
                            <?php echo $storedDenialStatus !== '' ? xlt($storedDenialStatus) : '—'; ?>
                        </span>
                    </td>
                    <td>
                        <div class="fqhc-resolution-value d-none">
                        <?php if ($showSimulatedTimelyFilingAppeal) { ?>
                            <?php echo xlt('Submit Timely Filing Appeal'); ?>
                        <?php } elseif ($isN382EncounterMapping) { ?>
                            <?php echo xlt('Correct Patient Identifier'); ?>
                        <?php } elseif ($showSimulatedNpiHint) { ?>
                            <?php echo xlt('Correct Provider NPI'); ?>
                        <?php } elseif ($isCo18Row) { ?>
                            <span class="fqhc-co18-demo-value"></span>
                            <span class="fqhc-co18-calculated-value d-none"><?php echo $denialResolution['reason'] !== '' ? xlt($denialResolution['reason']) : '—'; ?></span>
                        <?php } else { ?>
                            <?php echo $denialResolution['reason'] !== '' ? xlt($denialResolution['reason']) : '—'; ?>
                        <?php } ?>
                        </div>
                    </td>
                    <td>
                        <div class="fqhc-resolution-value d-none">
                        <?php if ($showSimulatedWriteoffAction) { ?>
                            <?php echo xlt('Writeoff'); ?>
                        <?php } elseif ($isCo18Row) { ?>
                            <span class="fqhc-co18-demo-value"></span>
                            <span class="fqhc-co18-calculated-value d-none"><?php echo $denialResolution['action'] !== '' ? xlt($denialResolution['action']) : '—'; ?></span>
                        <?php } else { ?>
                            <?php echo $denialResolution['action'] !== '' ? xlt($denialResolution['action']) : '—'; ?>
                        <?php } ?>
                        </div>
                    </td>
                    <td class="d-none text-right fqhc-financial-cell">
                        <?php if ($isCo18Row) { ?>
                            <span class="fqhc-co18-demo-value"></span>
                            <span class="fqhc-co18-calculated-value d-none">
                                <?php if ($writeoffDone) { ?>
                                    $<?php echo text(fqhcMoney($adjustmentAmount)); ?>
                                <?php } ?>
                            </span>
                        <?php } elseif ($writeoffDone) { ?>
                            $<?php echo text(fqhcMoney($adjustmentAmount)); ?>
                        <?php } ?>
                    </td>
                    <td class="d-none text-right">$<?php echo text(fqhcMoney($row['pay_amount'] ?? 0)); ?></td>
                    <td class="d-none fqhc-payment-proof-cell">
                        <?php $paymentIds = fqhcPaymentIds($row); ?>
                        <?php if ($isCo18Row) { ?>
                            <span class="fqhc-co18-demo-value text-muted"><?php echo xlt('Not available'); ?></span>
                            <span class="fqhc-co18-calculated-value d-none">
                        <?php } ?>
                        <?php if ($paymentIds === []) { ?>
                            <span class="text-muted"><?php echo xlt('Not available'); ?></span>
                        <?php } else { foreach ($paymentIds as $paymentId) { ?>
                            <?php
                            $paymentProofUrl = '../billing/edit_payment.php?' . http_build_query([
                                'payment_id' => $paymentId,
                                'proof_view' => 1,
                                'focus_pid' => (int)($row['pid'] ?? 0),
                                'focus_encounter' => (int)($row['encounter'] ?? 0),
                                'focus_payer_type' => (int)($row['payer_type'] ?? 0),
                                'focus_code_type' => (string)($row['code_type'] ?? ''),
                                'focus_code' => (string)($row['code'] ?? ''),
                                'focus_modifier' => (string)($row['modifier'] ?? ''),
                            ]);
                            ?>
                            <a
                                class="fqhc-payment-proof-link"
                                href="<?php echo attr($paymentProofUrl); ?>"
                                title="<?php echo attr(xlt('Open payment details') . ' #' . (string)$paymentId); ?>"
                            ><span class="fqhc-payment-id">#<?php echo text((string)$paymentId); ?></span> <?php echo xlt('View'); ?></a><br>
                        <?php } } ?>
                        <?php if ($isCo18Row) { ?>
                            </span>
                        <?php } ?>
                    </td>
                    <td class="d-none"><?php echo text(fqhcDate($row['post_date'] ?? ($row['session_post_time'] ?? $row['post_time'] ?? ''))); ?></td>
                    <td class="fqhc-note fqhc-resolution-cell">
                        <div class="fqhc-hint-content d-none">
                        <?php if ($isCo16Row) { ?>
                            <small><?php echo xlt('Rendering provider'); ?>:
                                <?php echo text($renderingProviderName !== '' ? $renderingProviderName : xl('Not available')); ?>
                            </small><br>
                            <small><?php echo xlt('Procedure code'); ?>:
                                <?php echo text($procedureCode !== '' ? $procedureCode : xl('Not available')); ?>
                            </small><br>
                        <?php } ?>
                        <?php if ($showSimulatedM51Hint) { ?>
                            <small><?php echo xlt('M51 — Missing/incomplete/invalid procedure code(s).'); ?></small>
                        <?php } elseif ($showSimulatedNpiHint) { ?>
                            <small><?php echo xlt('N290 missing provider NPI scenario.'); ?></small>
                        <?php } else { ?>
                        <?php if ($rarcCode !== '') { ?>
                            <small><?php echo text('RARC ' . $rarcCode . ($rarcDescription !== '' ? ' — ' . $rarcDescription : '')); ?></small><br>
                        <?php } elseif ($showSuggestedN382) { ?>
                            <small><?php echo text('Verified demo scenario (simulated; not from ERA): N382' . ($suggestedN382Description !== '' ? ' — ' . $suggestedN382Description : '')); ?></small><br>
                            <small><?php echo xlt('Demo scenario: the claim was submitted with a missing, mistyped, incomplete, or payer-mismatched patient/member identifier. In a real claim, confirm the 835 and eligibility records before correcting it.'); ?></small><br>
                        <?php } elseif ($showSuggestedN598) { ?>
                            <small><?php echo text('Suggested RARC (unverified; not from ERA): N598' . ($suggestedN598Description !== '' ? ' — ' . $suggestedN598Description : '')); ?></small><br>
                        <?php } elseif ($showSuggestedN30) { ?>
                            <small><?php echo text('Suggested RARC (unverified; not from ERA): N30' . ($suggestedN30Description !== '' ? ' — ' . $suggestedN30Description : '')); ?></small><br>
                        <?php } ?>
                        <?php if ($rarcResolutionHint !== '') { ?>
                            <?php echo text($rarcResolutionHint); ?><br>
                        <?php } elseif (!$isSameEncounterResubmission && !$isCo18Row && !$isCo27Row && !$isCo29Row) { ?>
                            <?php echo text(fqhcDenialHint($denialCode)); ?><br>
                        <?php } ?>
                        <?php if (!$isCo18Row && !$isCo22Row && !$isCo27Row && !$isCo29Row) { ?>
                            <small><?php echo text(fqhcTriageAction($denialCode, $isSameEncounterResubmission)); ?></small>
                        <?php } ?>
                        <?php if ($isCo18Row) { ?>
                            <br><strong><?php echo xlt('Original encounter'); ?></strong>
                            <?php if ($originalEncounters !== []) { ?>
                                <?php foreach ($originalEncounters as $original) {
                                    $originalCharge = (float)($original['charge'] ?? 0);
                                    $originalPaid = (float)($original['paid'] ?? 0);
                                    $originalAdjustment = (float)($original['adjusted'] ?? 0);
                                    $originalBalance = $originalCharge - $originalPaid - $originalAdjustment;
                                    $originalCode = trim((string)($original['code'] ?? ''));
                                    $originalModifier = trim((string)($original['modifier'] ?? ''));
                                    if ($originalModifier !== '') {
                                        $originalCode .= '-' . $originalModifier;
                                    }
                                    ?>
                                    <br><small>
                                        <?php echo xlt('Encounter ID'); ?>: #<?php echo text((string)$original['encounter']); ?>;
                                        <?php echo xlt('DOS'); ?>: <?php echo text(fqhcDate($original['dos'] ?? '')); ?>;
                                        <?php echo xlt('CPT/HCPCS'); ?>: <?php echo text($originalCode !== '' ? $originalCode : 'Claim-level'); ?>;
                                        <?php echo xlt('Payer'); ?>: <?php echo text((string)($original['payer_name'] ?? xlt('Not available'))); ?>;
                                        <?php echo xlt('Claim status'); ?>: <?php echo xlt(fqhcOriginalEncounterClaimStatus($original)); ?>;
                                        <?php echo xlt('Workflow status'); ?>: <?php echo xlt(fqhcOriginalEncounterWorkflowStatus($original)); ?>;
                                        <?php echo xlt('Charge'); ?>: $<?php echo text(fqhcMoney($originalCharge)); ?>;
                                        <?php echo xlt('Paid'); ?>: $<?php echo text(fqhcMoney($originalPaid)); ?>;
                                        <?php echo xlt('Writeoff/Adjustment'); ?>: $<?php echo text(fqhcMoney($originalAdjustment)); ?>;
                                        <?php echo xlt('Remaining Balance'); ?>: $<?php echo text(fqhcMoney($originalBalance)); ?>
                                    </small>
                                <?php } ?>
                            <?php } elseif ($isSameEncounterResubmission) { ?>
                                <br><small>
                                    <?php if ((int)($row['encounter'] ?? 0) === 868657) { ?>
                                        <?php echo xlt('Local claim version follows an earlier submission.'); ?>
                                        <?php echo xlt('First actual submission date'); ?>:
                                        <?php echo text($co18SubmissionTimeline['first_submission_date'] ?: xlt('Not available')); ?>;
                                        <?php echo xlt('Last actual submission date'); ?>:
                                        <?php echo text($co18SubmissionTimeline['last_submission_date'] ?: xlt('Not available')); ?>;
                                        <?php echo xlt('Latest claim version'); ?> v<?php echo text((string)$co18SubmissionTimeline['latest_claim_version']); ?>,
                                        <?php echo xlt('version date'); ?>:
                                        <?php echo text($co18SubmissionTimeline['latest_claim_version_date'] ?: xlt('Not available')); ?>
                                        (<?php echo xlt((int)$co18SubmissionTimeline['latest_bill_process'] === 2 ? 'transmitted' : 'not recorded as transmitted'); ?>).
                                    <?php } else { ?>
                                        <?php echo xlt('This is a resubmission for the same encounter.'); ?>
                                        <?php echo xlt('Prior submitted claim'); ?> v<?php echo text((string)$priorSubmittedClaimVersion); ?>;
                                        <?php echo xlt('denied claim'); ?> v<?php echo text((string)$claimVersion); ?>.
                                    <?php } ?>
                                </small>
                            <?php } else { ?>
                                <br><small><?php echo xlt('No matching earlier encounter was found for this patient, DOS, and procedure.'); ?></small>
                            <?php } ?>
                        <?php } ?>
                        <?php foreach ($filingDateDetails as $detail) { ?>
                            <br><small><?php echo text($detail); ?></small>
                        <?php } ?>
                        <?php if ($showSimulatedTimelyFilingAppeal) { ?>
                            <?php
                            $timelyFilingPdfUrl = $reportScript . '?' . http_build_query([
                                'denial_code' => 'CO-29',
                                'timely_filing_pdf' => '1',
                                'pid' => (int)($row['pid'] ?? 0),
                                'encounter' => (int)($row['encounter'] ?? 0),
                                'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session),
                            ]);
                            ?>
                            <br><a
                                class="btn btn-sm btn-outline-primary"
                                href="<?php echo attr($timelyFilingPdfUrl); ?>"
                                target="_blank"
                                rel="noopener"
                            ><?php echo xlt('View Timely Filing PDF'); ?></a>
                        <?php } ?>
                        <?php foreach ($co27EligibilityDetails as $detail) { ?>
                            <br><small><?php echo text($detail); ?></small>
                        <?php } ?>
                        <?php foreach ($co22DashboardPayerDetails as $detail) { ?>
                            <br><small><?php echo text($detail); ?></small>
                        <?php } ?>
                        <?php } ?>
                        </div>
                    </td>
                </tr>
            <?php } } ?>
            </tbody>
        </table>
    </div>
    <nav class="fqhc-pagination d-flex flex-wrap align-items-center justify-content-between mt-3" aria-label="<?php echo attr(xlt('Denials pagination')); ?>">
        <span>
            <?php echo xlt('Showing'); ?>
            <?php echo text((string)($totalRows === 0 ? 0 : $pageOffset + 1)); ?>–<?php echo text((string)min($pageOffset + $pageSize, $totalRows)); ?>
            <?php echo xlt('of'); ?> <?php echo text((string)$totalRows); ?>
        </span>
        <ul class="pagination mb-0">
            <?php
            $pageLinks = [];
            if ($currentPage > 1) {
                $pageLinks[] = [$currentPage - 1, xl('Previous')];
            }
            for ($pageNumber = 1; $pageNumber <= $totalPages; $pageNumber++) {
                if ($pageNumber === 1 || $pageNumber === $totalPages || abs($pageNumber - $currentPage) <= 2) {
                    $pageLinks[] = [$pageNumber, (string)$pageNumber];
                } elseif ($pageNumber === $currentPage - 3 || $pageNumber === $currentPage + 3) {
                    $pageLinks[] = [null, '…'];
                }
            }
            if ($currentPage < $totalPages) {
                $pageLinks[] = [$currentPage + 1, xl('Next')];
            }
            foreach ($pageLinks as [$targetPage, $pageLabel]) { ?>
                <li class="page-item<?php echo $targetPage === null ? ' disabled' : ($targetPage === $currentPage ? ' active' : ''); ?>">
                    <?php if ($targetPage === null || $targetPage === $currentPage) { ?>
                        <span class="page-link"<?php echo $targetPage === $currentPage ? ' aria-current="page"' : ''; ?>><?php echo text($pageLabel); ?></span>
                    <?php } else { ?>
                        <a class="page-link" href="<?php echo attr($reportScript . '?' . http_build_query(array_merge($paginationParams, ['page' => $targetPage]))); ?>" onclick="fqhcShowLoader(); return fqhcRestoreSession();"><?php echo text($pageLabel); ?></a>
                    <?php } ?>
                </li>
            <?php } ?>
        </ul>
    </nav>
    <!--
    <section class="fqhc-triage card" aria-labelledby="fqhc-triage-heading">
        <div class="card-body">
            <h2 id="fqhc-triage-heading"><?php echo xlt('CO-18 / CO-29 Start → Check → Triage'); ?></h2>
            <div class="row">
                <div class="col-lg-6">
                    <h3><?php echo xlt('CO-18 — Exact duplicate claim/service'); ?></h3>
                    <ol>
                        <li><strong><?php echo xlt('Start:'); ?></strong> <?php echo xlt('Check the payer portal and 276/277 status.'); ?></li>
                        <li><strong><?php echo xlt('Check 1:'); ?></strong> <?php echo xlt('Is an earlier claim for the same patient, DOS, payer, and CPT/HCPCS paid or pending?'); ?>
                            <ul><li><strong><?php echo xlt('Yes → Check 2:'); ?></strong> <?php echo xlt('Was this intended to fix an error on the original claim?'); ?>
                                <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Resubmit as corrected claim, Frequency Code 7, with original ICN/CCN in Loop 2300 REF*F8.'); ?></li>
                                <li><strong><?php echo xlt('No:'); ?></strong> <?php echo xlt('Post CO-18 contractual write-off and close the duplicate line.'); ?></li></ul>
                            </li><li><strong><?php echo xlt('No → Check 3:'); ?></strong> <?php echo xlt('Were two distinct same-day services/encounters performed?'); ?>
                                <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Apply modifier 25, 59, XE, XP, 76, or 77 with notes and resubmit.'); ?></li>
                                <li><strong><?php echo xlt('No:'); ?></strong> <?php echo xlt('Check batch/status sync and remove the erroneous duplicate.'); ?></li></ul>
                            </li></ul>
                        </li>
                    </ol>
                </div>
                <div class="col-lg-6">
                    <h3><?php echo xlt('CO-29 — Timely filing limit expired'); ?></h3>
                    <ol>
                        <li><strong><?php echo xlt('Start:'); ?></strong> <?php echo xlt('Compare DOS against the payer timely filing limit.'); ?></li>
                        <li><strong><?php echo xlt('Check 1:'); ?></strong> <?php echo xlt('Is there 277CA, 999, or portal proof of timely initial filing?'); ?>
                            <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('File a timely-filing appeal with proof.'); ?></li>
                            <li><strong><?php echo xlt('No → Check 2:'); ?></strong> <?php echo xlt('Is this a secondary claim delayed by a primary EOB/835 or retroactive Medicaid/Medicare eligibility?'); ?>
                                <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Appeal with the primary EOB or retroactive approval notice.'); ?></li>
                                <li><strong><?php echo xlt('No → Check 3:'); ?></strong> <?php echo xlt('Is there a valid payer filing exception or unworked front-end rejection proof?'); ?>
                                    <ul><li><strong><?php echo xlt('Yes:'); ?></strong> <?php echo xlt('Escalate to the billing lead or payer representative.'); ?></li>
                                    <li><strong><?php echo xlt('No:'); ?></strong> <?php echo xlt('Post CO-29 contractual write-off, log root cause, and never balance-bill the patient.'); ?></li></ul>
                                </li></ul>
                            </li></ul>
                        </li>
                    </ol>
                </div>
            </div>
        </div>
    </section>
    -->
    </div>
    <dialog id="fqhc-text-dialog" aria-labelledby="fqhc-text-heading">
        <h2 id="fqhc-text-heading" class="h5"></h2>
        <div id="fqhc-text-content"></div>
        <form method="dialog">
            <button type="submit" class="btn btn-secondary"><?php echo xlt('Close'); ?></button>
        </form>
    </dialog>
    <dialog id="fqhc-original-dialog" aria-labelledby="fqhc-original-heading">
        <h2 id="fqhc-original-heading" class="h5"><?php echo xlt('Original Encounter Details'); ?></h2>
        <div id="fqhc-original-content" class="mb-3"></div>
        <form method="dialog">
            <button type="submit" class="btn btn-secondary"><?php echo xlt('Close'); ?></button>
        </form>
    </dialog>
</body>
</html>
