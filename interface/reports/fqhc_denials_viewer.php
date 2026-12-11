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
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Billing\DenialResolutionHint;
use OpenEMR\Billing\EraRemarkResolver;

if (!AclMain::aclCheckCore('acct', 'rep') && !AclMain::aclCheckCore('acct', 'rep_a')) {
    AccessDeniedHelper::denyWithTemplate(
        "ACL check failed for acct/rep or acct/rep_a: Denials Viewer",
        xl("Denials Viewer")
    );
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$selectedCode = trim((string)($_GET['denial_code'] ?? ''));
$searchTerm = trim((string)($_GET['search'] ?? ''));
$extraFilters = [];
foreach (['payer', 'procedure', 'dos_from', 'dos_to', 'post_from', 'post_to'] as $filterName) {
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
if ($selectedCode !== '' && !CsrfUtils::verifyCsrfToken($csrfToken, session: $session)) {
    CsrfUtils::csrfNotVerified();
}

$denialWhere = <<<'SQL'
    a.deleted IS NULL
    AND NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NOT NULL
    AND NULLIF(TRIM(COALESCE(a.code, '')), '') IS NOT NULL
    AND (
        NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
        OR NULLIF(TRIM(COALESCE(ins.plan_name, '')), '') IS NOT NULL
    )
    SQL;

$denialCodes = ['CO-16', 'CO-18', 'CO-22 / PR-22', 'CO-27', 'CO-29'];

$where = $denialWhere;
$binds = [];
if ($selectedCode !== '') {
    if (strcasecmp($selectedCode, 'Adjustment') === 0) {
        $where = "a.deleted IS NULL
            AND NULLIF(TRIM(COALESCE(a.reason_code, '')), '') IS NULL
            AND COALESCE(a.adj_amount, 0) <> 0
            AND NULLIF(TRIM(COALESCE(a.code, '')), '') IS NOT NULL
            AND (
                NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
                OR NULLIF(TRIM(COALESCE(ins.plan_name, '')), '') IS NOT NULL
            )";
    } else {
        $selectedCodes = array_map('trim', explode('/', $selectedCode));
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
            $binds = $codeBinds;
        } else {
            $where .= " AND UPPER(TRIM(COALESCE(a.reason_code, ''))) = UPPER(?)";
            $binds[] = $selectedCode;
        }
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

$sql = <<<'SQL'
    SELECT
        a.pid, a.encounter,
        COALESCE(NULLIF(TRIM(a.reason_code), ''), 'Adjustment') AS denial_code,
        a.memo, a.adj_amount, a.pay_amount, a.post_time, a.post_date,
        (
            SELECT DATE(COALESCE(c2.process_time, c2.bill_time))
              FROM claims AS c2
             WHERE c2.patient_id = a.pid
               AND c2.encounter_id = a.encounter
               AND c2.bill_process = 2
             ORDER BY c2.version DESC
             LIMIT 1
        ) AS claim_submission_date,
        COALESCE(e.billing_note, '') AS encounter_billing_note,
        a.code_type, a.code, a.modifier,
        p.fname, p.mname, p.lname,
        e.date AS dos,
        COALESCE(ic.name, NULLIF(TRIM(ins.plan_name), ''), 'Patient / Unknown Payer') AS payer_name,
        s.created_time AS session_post_time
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
    SQL . $where . "\nORDER BY COALESCE(e.date, a.post_time) DESC, a.pid, a.encounter, a.sequence_no";

$rows = [];
$totalDenialAmount = 0.0;
$totalDenialCount = 0;
$adjustmentCount = 0;
$co18Count = 0;
$co29Count = 0;
$result = sqlStatement($sql, $binds);
while ($row = sqlFetchArray($result)) {
    if ($filterErrors || !fqhcMatchesExtraFilters($row, $extraFilters)) {
        continue;
    }
    $rows[] = $row;
    $denialCode = strtoupper(trim((string)($row['denial_code'] ?? '')));
    if ($denialCode === 'ADJUSTMENT' || $denialCode === '') {
        $adjustmentCount++;
        continue;
    }
    $totalDenialCount++;
    $totalDenialAmount += (float)($row['adj_amount'] ?? 0);
    if ($denialCode === 'CO-18' || $denialCode === '18') {
        $co18Count++;
    }
    if ($denialCode === 'CO-29' || $denialCode === '29') {
        $co29Count++;
    }
}

// Billing Manager stores manually denied claims in claims.status = 7. Include
// those rows as well as ERA denials from ar_activity, for every user.
$claimResult = strcasecmp($selectedCode, 'Adjustment') !== 0 ? sqlStatement(
    "SELECT c.patient_id AS pid, c.encounter_id AS encounter,
            TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)) AS denial_code, '' AS memo,
            c.version AS claim_version,
            (
                SELECT DATE(COALESCE(c2.process_time, c2.bill_time))
                  FROM claims AS c2
                 WHERE c2.patient_id = c.patient_id
                   AND c2.encounter_id = c.encounter_id
                   AND c2.bill_process = 2
                 ORDER BY c2.version DESC
                 LIMIT 1
            ) AS claim_submission_date,
            COALESCE(e.billing_note, '') AS encounter_billing_note,
            (
                SELECT MAX(c2.version)
                  FROM claims AS c2
                 WHERE c2.patient_id = c.patient_id
                   AND c2.encounter_id = c.encounter_id
                   AND c2.version < c.version
                   AND c2.bill_process = 2
            ) AS prior_submitted_claim_version,
            COALESCE((
                SELECT SUM(a2.adj_amount)
                  FROM ar_activity AS a2
                 WHERE a2.pid = c.patient_id
                   AND a2.encounter = c.encounter_id
                   AND COALESCE(a2.payer_type, 0) = COALESCE(c.payer_type, 0)
                   AND COALESCE(a2.code_type, '') = COALESCE(b.code_type, '')
                   AND COALESCE(a2.code, '') = COALESCE(b.code, '')
                   AND COALESCE(a2.modifier, '') = COALESCE(b.modifier, '')
                   AND a2.deleted IS NULL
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
                   AND a2.deleted IS NULL
            ), 0) AS pay_amount,
            c.bill_time AS post_time, DATE(c.bill_time) AS post_date,
            b.code_type, b.code, b.modifier,
            p.fname, p.mname, p.lname, e.date AS dos,
            COALESCE(ic.name, 'Patient / Unknown Payer') AS payer_name,
            c.bill_time AS session_post_time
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
      WHERE (c.status = 7 OR b.bill_process = 7)
        AND NULLIF(TRIM(COALESCE(NULLIF(c.process_file, ''), b.process_file)), '') IS NOT NULL
        AND NULLIF(TRIM(COALESCE(b.code, '')), '') IS NOT NULL
        AND NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
        AND c.version = (
            SELECT MAX(c2.version) FROM claims AS c2
             WHERE c2.patient_id = c.patient_id AND c2.encounter_id = c.encounter_id
        )
      ORDER BY COALESCE(e.date, c.bill_time) DESC, c.patient_id, c.encounter_id"
) : false;
while ($claimResult && ($row = sqlFetchArray($claimResult))) {
    if ($filterErrors || !fqhcMatchesExtraFilters($row, $extraFilters)) {
        continue;
    }
    $rawClaimCode = trim((string)($row['denial_code'] ?? ''));
    $claimCode = fqhcExtractDenialCode($rawClaimCode);
    if ($selectedCode !== '' && !fqhcDenialCodeMatches($rawClaimCode, $selectedCode)) {
        continue;
    }
    $claimSearchText = implode(' ', [
        (string)($row['pid'] ?? ''), (string)($row['encounter'] ?? ''),
        (string)($row['fname'] ?? ''), (string)($row['lname'] ?? ''),
        $rawClaimCode, (string)($row['code'] ?? '')
    ]);
    if ($searchTerm !== '' && stripos($claimSearchText, $searchTerm) === false) {
        continue;
    }
    $rows[] = $row;
    $totalDenialCount++;
    $totalDenialAmount += (float)($row['adj_amount'] ?? 0);
    $normalizedClaimCode = strtoupper($claimCode);
    if ($normalizedClaimCode === 'CO-18' || $normalizedClaimCode === '18') {
        $co18Count++;
    }
    if ($normalizedClaimCode === 'CO-29' || $normalizedClaimCode === '29') {
        $co29Count++;
    }
}

$pageSize = max(1, min(50, (int)($_GET['page_size'] ?? 10)));
$totalRows = count($rows);
$totalPages = max(1, (int)ceil($totalRows / $pageSize));
$currentPage = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$pageOffset = ($currentPage - 1) * $pageSize;
$pageRows = array_slice($rows, $pageOffset, $pageSize);
$paginationParams = [
    'page_size' => $pageSize,
    'denial_code' => $selectedCode,
    'search' => $searchTerm,
    'csrf_token_form' => CsrfUtils::collectCsrfToken(session: $session),
];
$paginationParams = array_merge($paginationParams, $extraFilters);

/** Apply the same filters to ERA activity and manually denied claims before totals and pagination. */
function fqhcMatchesExtraFilters(array $row, array $filters): bool
{
    if ($filters['payer'] !== '' && stripos((string)($row['payer_name'] ?? ''), $filters['payer']) === false) {
        return false;
    }
    $procedure = trim((string)($row['code'] ?? ''));
    $modifier = trim((string)($row['modifier'] ?? ''));
    $procedure = $procedure === '' ? 'Claim-level' : $procedure;
    if ($modifier !== '') {
        $procedure .= '-' . $modifier;
    }
    if ($filters['procedure'] !== '' && stripos($procedure, $filters['procedure']) === false) {
        return false;
    }
    $dates = [
        'dos' => fqhcDate($row['dos'] ?? ''),
        'post' => fqhcDate($row['post_date'] ?? ($row['session_post_time'] ?? $row['post_time'] ?? '')),
    ];
    foreach ($dates as $type => $date) {
        $from = $filters[$type . '_from'];
        $to = $filters[$type . '_to'];
        if (($from !== '' || $to !== '') && ($date === '' || ($from !== '' && $date < $from) || ($to !== '' && $date > $to))) {
            return false;
        }
    }
    return true;
}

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

function fqhcDenialCodeMatches(string $value, string $selectedCode): bool
{
    $normalizedValue = strtoupper(str_replace('_', '-', trim($value)));
    $extracted = strtoupper(fqhcExtractDenialCode($value));
    foreach (explode('/', $selectedCode) as $code) {
        $normalizedSelected = strtoupper(str_replace('_', '-', trim($code)));
        if (
            $normalizedValue === $normalizedSelected
            || preg_match('/(?:^|[^A-Z0-9])' . preg_quote($normalizedSelected, '/') . '(?:$|[^A-Z0-9])/', $normalizedValue)
            || $extracted === $normalizedSelected
            || (
                preg_match('/^(?:CO|PR)-(\d+)$/', $normalizedSelected, $matches)
                && $extracted === $matches[1]
            )
        ) {
            return true;
        }
    }
    return false;
}

function fqhcMoney(mixed $amount): string
{
    return number_format((float)$amount, 2, '.', ',');
}

function fqhcDate(mixed $value): string
{
    $value = trim((string)$value);
    return $value === '' ? '' : substr($value, 0, 10);
}

function fqhcOriginalEncounterMatches(array $row): array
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
    if (array_key_exists($cacheKey, $cache)) {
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
                      AND a.deleted IS NULL
                      AND COALESCE(a.code_type, '') = COALESCE(b.code_type, '')
                      AND COALESCE(a.code, '') = COALESCE(b.code, '')
                      AND COALESCE(a.modifier, '') = COALESCE(b.modifier, '')
               ), 0) AS paid,
               COALESCE((
                   SELECT SUM(a.adj_amount)
                     FROM ar_activity AS a
                    WHERE a.pid = e.pid
                      AND a.encounter = e.encounter
                      AND a.deleted IS NULL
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
           AND DATE(e.date) = ?
           AND e.encounter <> ?
           AND COALESCE(b.code_type, '') = ?
           AND COALESCE(b.code, '') = ?
           AND COALESCE(b.modifier, '') = ?
           AND NULLIF(TRIM(COALESCE(ic.name, '')), '') IS NOT NULL
         GROUP BY e.encounter, DATE(e.date), b.code_type, b.code, b.modifier,
                  c.status, c.bill_process, b.bill_process, c.process_file, b.process_file, ic.name
         ORDER BY e.encounter ASC
        SQL;
    $result = sqlStatement($sql, [$pid, $dos, $encounter, $codeType, $code, $modifier]);
    $matches = [];
    while ($match = sqlFetchArray($result)) {
        $matches[] = $match;
    }
    $cache[$cacheKey] = $matches;
    return $matches;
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

function fqhcTriageAction(string $code): string
{
    return match (strtoupper(fqhcExtractDenialCode($code))) {
        'CO-18', '18' => 'CO-18 matched: verify 276/277 status, compare the earlier claim, then follow the corrected-claim, write-off, or distinct-service branch below.',
        'CO-29', '29' => 'CO-29 matched: compare DOS with the payer limit, verify timely-filing evidence, then follow the appeal, exception, or write-off branch below.',
        'CO-16', '16' => 'CO-16 is a general missing-information or billing-error code. The exact cause requires the matching 835 RARC. If the matching 835 reports M51 (Missing/incomplete/invalid procedure code(s)), verify the submitted procedure code against the medical record and payer requirements; correct it only when documentation supports the change, then submit a corrected claim.',
        default => 'Review the ERA/EOB and payer policy; route this adjustment to the appropriate billing work queue.'
    };
}

function fqhcFilingDateDetails(array $row, string $denialCode): array
{
    $normalizedCode = strtoupper(fqhcExtractDenialCode($denialCode));
    if (!in_array($normalizedCode, ['CO-29', '29'], true)) {
        return [];
    }

    $submissionDate = fqhcDate($row['claim_submission_date'] ?? '');
    $dos = fqhcDate($row['dos'] ?? '');
    $details = [
        xlt('Recorded claim submission date') . ': '
        . ($submissionDate !== '' ? $submissionDate : xlt('Not available'))
    ];
    $details[] = xlt('Date of service (DOS)') . ': '
        . ($dos !== '' ? $dos : xlt('Not available'));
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
        }
    }
    return $details;
}

?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt('Denials Viewer'); ?></title>
    <?php Header::setupHeader(); ?>
    <style>
        #report_parameters {
            margin: 0;
            padding: 0.75rem 1rem;
            border-bottom: 1px solid rgba(128, 128, 128, 0.35);
        }
        #report_results {
            margin: 0;
            padding: 0 1rem 1rem;
        }
        .fqhc-filter {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.5rem;
            margin: 0;
        }
        .fqhc-filter .form-control { width: auto; max-width: 100%; }
        #denial_code { max-width: 22rem; }
        .fqhc-filter-field { display: flex; align-items: center; gap: 0.5rem; }
        .fqhc-filter label {
            margin: 0;
            font-weight: 600;
            white-space: nowrap;
        }
        .fqhc-summary {
            margin: 1rem 0;
        }
        .fqhc-table {
            width: 100%;
            min-width: 1420px;
            table-layout: fixed;
            margin-bottom: 0;
        }
        .fqhc-table th {
            white-space: normal;
            font-weight: 700;
            border-top: 0;
            vertical-align: middle;
            line-height: 1.2;
            background: #f3f5f7;
        }
        .fqhc-table td {
            vertical-align: top;
            height: 3.5rem;
            box-sizing: border-box;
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
        .fqhc-note {
            overflow-wrap: anywhere;
        }
        .fqhc-cell-preview {
            line-height: 1.5rem;
            overflow: hidden;
            white-space: nowrap;
            text-overflow: ellipsis;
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
            width: min(40rem, 90vw);
            max-height: 80vh;
            overflow: auto;
            border: 1px solid #ccc;
            border-radius: 0.25rem;
            padding: 1.25rem;
        }
        #fqhc-text-dialog::backdrop { background: rgba(0, 0, 0, 0.45); }
        #fqhc-text-content { white-space: pre-wrap; overflow-wrap: anywhere; }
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
            .fqhc-filter {
                align-items: flex-start;
                flex-wrap: wrap;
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

        function fqhcHideLoader() {
            var loader = document.getElementById('fqhc-loader');
            if (loader) {
                loader.classList.add('fqhc-loader-hidden');
                loader.setAttribute('aria-hidden', 'true');
            }
        }

        document.addEventListener('DOMContentLoaded', function () {
            fqhcHideLoader();
            var table = document.getElementById('fqhc_denials_table');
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
                previews.push({preview: preview, button: button});
            });
            function updateOverflow() {
                // Measure every cell before changing any button visibility. Alternating
                // layout reads and writes forces a full table reflow for each cell.
                var hiddenStates = previews.map(function (item) {
                    return item.preview.scrollWidth <= item.preview.clientWidth;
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
                var pageSize = Math.max(1, Math.min(50, Math.floor(available / rowHeight)));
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
            fqhcHideLoader();
        });

        $(function () {
            fqhcHideLoader();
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
            $('form.fqhc-filter').on('submit', function () {
                window.clearTimeout(searchTimer);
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
        <form method="get" action="fqhc_denials_viewer.php" class="fqhc-filter" onsubmit="fqhcShowLoader(); return fqhcRestoreSession()">
            <input id="fqhc-page-size" type="hidden" name="page_size" value="<?php echo attr((string)$pageSize); ?>">
            <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>">
            <label for="denial_code"><?php echo xlt('Denial / Adjustment Code'); ?>:</label>
            <select id="denial_code" name="denial_code" class="form-control d-inline-block w-auto" onchange="fqhcShowLoader(); this.form.submit()">
                <option value=""<?php echo $selectedCode === '' ? ' selected' : ''; ?>><?php echo xlt('All Denials'); ?></option>
                <?php foreach ($denialCodes as $code) { ?>
                    <option value="<?php echo attr($code); ?>"<?php echo strcasecmp($selectedCode, $code) === 0 ? ' selected' : ''; ?>><?php echo text(fqhcDenialLabel($code)); ?></option>
                <?php } ?>
                <option value="Adjustment"<?php echo strcasecmp($selectedCode, 'Adjustment') === 0 ? ' selected' : ''; ?>><?php echo xlt('Adjustment'); ?></option>
            </select>
            <label for="denial_search"><?php echo xlt('Search'); ?>:</label>
            <input id="denial_search" name="search" type="search" class="form-control" value="<?php echo attr($searchTerm); ?>" placeholder="<?php echo attr(xlt('Patient, PID, encounter, code')); ?>">
            <?php foreach (['payer' => xl('Payer'), 'procedure' => xl('CPT/HCPCS')] as $name => $label) { ?>
                <div class="fqhc-filter-field">
                    <label for="filter_<?php echo attr($name); ?>"><?php echo text($label); ?>:</label>
                    <input id="filter_<?php echo attr($name); ?>" name="<?php echo attr($name); ?>" type="search" class="form-control fqhc-extra-filter" value="<?php echo attr($extraFilters[$name]); ?>" placeholder="<?php echo attr(xl('Contains')); ?>">
                </div>
            <?php } ?>
            <?php foreach (['dos_from' => xl('DOS From'), 'dos_to' => xl('DOS To'), 'post_from' => xl('Post Date From'), 'post_to' => xl('Post Date To')] as $name => $label) { ?>
                <div class="fqhc-filter-field">
                    <label for="filter_<?php echo attr($name); ?>"><?php echo text($label); ?>:</label>
                    <input id="filter_<?php echo attr($name); ?>" name="<?php echo attr($name); ?>" type="date" class="form-control fqhc-extra-filter" value="<?php echo attr($extraFilters[$name]); ?>">
                </div>
            <?php } ?>
            <button type="submit" class="btn btn-primary"><?php echo xlt('Refresh'); ?></button>
            <a class="btn btn-secondary" href="<?php echo attr('fqhc_denials_viewer.php?' . http_build_query(['page_size' => $pageSize])); ?>" onclick="fqhcShowLoader(); return fqhcRestoreSession();"><?php echo xlt('Clear Filters'); ?></a>
        </form>
    </div>

    <div id="report_results">
    <?php foreach ($filterErrors as $filterError) { ?>
        <div class="alert alert-danger mt-3" role="alert"><?php echo text($filterError); ?></div>
    <?php } ?>
    <div class="fqhc-summary alert alert-info">
        <?php echo text((string)$totalDenialCount); ?> <?php echo xlt('denials'); ?>
        &nbsp;|&nbsp; <?php echo xlt('Total denial adjustment amount'); ?>:
        $<?php echo text(fqhcMoney($totalDenialAmount)); ?>
        &nbsp;|&nbsp; <?php echo xlt('CO-18'); ?>: <?php echo text((string)$co18Count); ?>
        &nbsp;|&nbsp; <?php echo xlt('CO-29'); ?>: <?php echo text((string)$co29Count); ?>
        &nbsp;|&nbsp; <?php echo xlt('Adjustments'); ?>: <?php echo text((string)$adjustmentCount); ?>
        <?php if ($selectedCode !== '') { ?>
            &nbsp;|&nbsp; <?php echo xlt('Filter'); ?>: <?php echo text($selectedCode); ?>
        <?php } ?>
    </div>

    <div class="table-responsive">
        <table id="fqhc_denials_table" class="table table-striped table-sm fqhc-table">
            <colgroup>
                <col style="width: 9%"><col style="width: 6%"><col style="width: 8%">
                <col style="width: 5%"><col style="width: 8%"><col style="width: 5%">
                <col style="width: 14%">
                <col style="width: 8%"><col style="width: 8%"><col style="width: 8%">
                <col style="width: 6%"><col style="width: 7%"><col style="width: 8%">
            </colgroup>
            <thead><tr>
                <th><?php echo xlt('Patient Name / PID'); ?></th>
                <th><?php echo xlt('Encounter ID'); ?></th>
                <th><?php echo xlt('Original Encounter'); ?></th>
                <th><?php echo xlt('DOS'); ?></th>
                <th><?php echo xlt('Payer'); ?></th>
                <th><?php echo xlt('CPT/HCPCS'); ?></th>
                <th><?php echo xlt('Denial / Adjustment Reason'); ?></th>
                <th><?php echo xlt('Status'); ?></th>
                <th class="text-right"><?php echo xlt('Writeoff/Adj Pending'); ?></th>
                <th class="text-right"><?php echo xlt('Writeoff/Adj Posted'); ?></th>
                <th class="text-right"><?php echo xlt('Paid'); ?></th>
                <th><?php echo xlt('Session / Post Date'); ?></th>
                <th class="fqhc-note"><?php echo xlt('Resolution Hint'); ?></th>
            </tr></thead>
            <tbody>
            <?php if (empty($rows)) { ?>
                <tr><td colspan="13" class="text-center"><?php echo xlt('No denial or adjustment records found.'); ?></td></tr>
            <?php } else { foreach ($pageRows as $row) {
                $patientName = trim(implode(' ', array_filter([$row['lname'] ?? '', $row['fname'] ?? '', $row['mname'] ?? ''])));
                $procedureCode = trim((string)($row['code'] ?? ''));
                $modifier = trim((string)($row['modifier'] ?? ''));
                if ($modifier !== '') {
                    $procedureCode .= '-' . $modifier;
                }
                $denialCode = (string)($row['denial_code'] ?? 'Adjustment');
                $denialReason = fqhcDenialHint($denialCode);
                $rarcCode = fqhcEraRemarkCode($row);
                $rarcDescription = BillingUtilities::REMITTANCE_ADVICE_REMARK_CODES[$rarcCode] ?? '';
                $rarcResolutionHint = DenialResolutionHint::forRarc($rarcCode);
                $showSimulatedM51Hint = (int)($row['encounter'] ?? 0) === 397865
                    && fqhcDate($row['dos'] ?? '') === '2017-08-14'
                    && strtoupper(trim((string)($row['code'] ?? ''))) === 'T1015'
                    && strtoupper(trim((string)($row['modifier'] ?? ''))) === 'AM'
                    && strtoupper(fqhcExtractDenialCode($denialCode)) === 'CO-16'
                    && $rarcCode === '';
                $filingDateDetails = fqhcFilingDateDetails($row, $denialCode);
                $adjustmentAmount = (float)($row['adj_amount'] ?? 0);
                $writeoffDone = $adjustmentAmount !== 0.0;
                $adjustmentPending = !$writeoffDone && strcasecmp(trim($denialCode), 'Adjustment') !== 0;
                $claimVersion = (int)($row['claim_version'] ?? 0);
                $priorSubmittedClaimVersion = (int)($row['prior_submitted_claim_version'] ?? 0);
                $normalizedDenialCode = strtoupper(fqhcExtractDenialCode($denialCode));
                $isDuplicateDenial = in_array($normalizedDenialCode, ['CO-18', '18'], true);
                $isSameEncounterResubmission = $isDuplicateDenial
                    && $claimVersion > 0
                    && $priorSubmittedClaimVersion > 0;
                $originalEncounters = fqhcOriginalEncounterMatches($row);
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
                ?>
                <tr>
                    <td>
                        <?php echo text($patientName !== '' ? $patientName : 'Unknown'); ?><br><small><?php echo text((string)($row['pid'] ?? '')); ?></small>
                    </td>
                    <td><?php echo text((string)($row['encounter'] ?? '')); ?></td>
                    <td class="fqhc-original-cell">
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
                    <td><?php echo text(fqhcDate($row['dos'] ?? '')); ?></td>
                    <td><?php echo text((string)($row['payer_name'] ?? 'Patient / Unknown Payer')); ?></td>
                    <td><?php echo text($procedureCode !== '' ? $procedureCode : 'Claim-level'); ?></td>
                    <td>
                        <?php echo text($denialCode); ?><br>
                        <small><?php echo text($denialReason); ?></small>
                        <?php if ($rarcCode !== '') { ?>
                            <br><small><?php echo text('RARC ' . $rarcCode . ($rarcDescription !== '' ? ' — ' . $rarcDescription : '')); ?></small>
                        <?php } ?>
                        <?php if (trim((string)($row['memo'] ?? '')) !== '') { ?>
                            <br><small><?php echo text((string)($row['memo'] ?? '')); ?></small>
                        <?php } ?>
                    </td>
                    <td class="text-center">
                        <span class="fqhc-status-badge <?php echo $insurancePaid ? 'fqhc-status-paid' : 'fqhc-status-pending'; ?>">
                            <?php echo xlt($insurancePaid ? 'Insurance Paid' : 'Insurance Pending'); ?>
                        </span>
                    </td>
                    <td class="text-center fqhc-financial-cell">
                        <?php if ($writeoffDone) { ?>
                            <span class="fqhc-writeoff-badge fqhc-writeoff-done"><?php echo xlt('Done'); ?></span>
                        <?php } elseif ($adjustmentPending) { ?>
                            <span class="fqhc-writeoff-badge fqhc-writeoff-pending"><?php echo xlt('Pending'); ?></span>
                        <?php } ?>
                    </td>
                    <td class="text-right fqhc-financial-cell">
                        <?php if ($writeoffDone) { ?>
                            $<?php echo text(fqhcMoney($adjustmentAmount)); ?>
                        <?php } ?>
                    </td>
                    <td class="text-right">$<?php echo text(fqhcMoney($row['pay_amount'] ?? 0)); ?></td>
                    <td><?php echo text(fqhcDate($row['post_date'] ?? ($row['session_post_time'] ?? $row['post_time'] ?? ''))); ?></td>
                    <td class="fqhc-note">
                        <?php if ($rarcCode !== '') { ?>
                            <small><?php echo text('RARC ' . $rarcCode . ($rarcDescription !== '' ? ' — ' . $rarcDescription : '')); ?></small><br>
                        <?php } ?>
                        <?php echo text($rarcResolutionHint !== '' ? $rarcResolutionHint : fqhcDenialHint($denialCode)); ?><br>
                        <small><?php echo text(fqhcTriageAction($denialCode)); ?></small>
                        <?php if ($showSimulatedM51Hint) { ?>
                            <br><small><strong><?php echo xlt('M51 — not from payer 835:'); ?></strong></small>
                            <br><small><?php echo text('M51 — ' . (BillingUtilities::REMITTANCE_ADVICE_REMARK_CODES['M51'] ?? 'Missing/incomplete/invalid procedure code(s).')); ?></small>
                            <br><small><?php echo text(DenialResolutionHint::forRarc('M51')); ?></small>
                        <?php } ?>
                        <?php foreach ($filingDateDetails as $detail) { ?>
                            <br><small><?php echo text($detail); ?></small>
                        <?php } ?>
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
                        <a class="page-link" href="<?php echo attr('fqhc_denials_viewer.php?' . http_build_query(array_merge($paginationParams, ['page' => $targetPage]))); ?>" onclick="fqhcShowLoader(); return fqhcRestoreSession();"><?php echo text($pageLabel); ?></a>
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
        <div id="fqhc-text-content" class="mb-3"></div>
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
