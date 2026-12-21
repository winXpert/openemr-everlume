<?php

require_once(__DIR__ . '/../globals.php');

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;

if (!AclMain::aclCheckCore('patients', 'med')) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for patients/med: Patient Encounter Viewer',
        xl('Patient Encounter Viewer')
    );
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$patientFilter = trim((string)($_GET['patient'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$pageSize = 20;
$searchError = '';
$rows = [];
$totalRows = 0;
$authDemo = AclMain::aclCheckCore('patients', 'demo');
$authCodingA = AclMain::aclCheckCore('encounters', 'coding_a');
$authCoding = AclMain::aclCheckCore('encounters', 'coding');

if (strlen($patientFilter) > 100) {
    $searchError = xl('Patient search must be 100 characters or fewer.');
} elseif ($patientFilter !== '' && !ctype_digit($patientFilter) && strlen($patientFilter) < 2) {
    $searchError = xl('Enter at least two characters of the patient name or an exact patient ID.');
} elseif ($patientFilter !== '') {
    if (ctype_digit($patientFilter)) {
        $patientCondition = '(p.pid = ? OR p.pubpid = ?)';
        $searchBinds = [$patientFilter, $patientFilter];
    } else {
        $nameConditions = [];
        $searchBinds = [];
        foreach (preg_split('/\s+/', $patientFilter, -1, PREG_SPLIT_NO_EMPTY) as $nameTerm) {
            $nameConditions[] = "LOCATE(LOWER(?), LOWER(CONCAT_WS(' ', p.fname, p.mname, p.lname))) > 0";
            $searchBinds[] = $nameTerm;
        }
        $patientCondition = '(' . implode(' AND ', $nameConditions) . ')';
    }

    $encounterFromWhere = "
        FROM form_encounter AS fe
        JOIN patient_data AS p ON p.pid = fe.pid
        LEFT JOIN users AS u ON u.id = fe.provider_id
        WHERE EXISTS (
            SELECT 1
              FROM forms AS f
             WHERE f.pid = fe.pid
               AND f.encounter = fe.encounter
               AND f.formdir = 'newpatient'
               AND f.deleted = 0
        )
        AND $patientCondition
    ";
    $countRow = sqlQuery('SELECT COUNT(*) AS total ' . $encounterFromWhere, $searchBinds);
    $totalRows = (int)($countRow['total'] ?? 0);
    $totalPages = max(1, (int)ceil($totalRows / $pageSize));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $pageSize;

    if ($totalRows > 0) {
        $query = "
            SELECT
                fe.pid,
                fe.encounter,
                fe.date,
                fe.reason,
                fe.pc_catid,
                fe.sensitivity,
                p.pubpid,
                p.fname,
                p.mname,
                p.lname,
                u.fname AS provider_fname,
                u.mname AS provider_mname,
                u.lname AS provider_lname,
                (
                    SELECT f.user
                      FROM forms AS f
                     WHERE f.pid = fe.pid
                       AND f.encounter = fe.encounter
                       AND f.formdir = 'newpatient'
                       AND f.deleted = 0
                     ORDER BY f.id DESC
                     LIMIT 1
                ) AS form_user,
                (
                    SELECT GROUP_CONCAT(
                        CONCAT(COALESCE(l.type, ''), ': ', COALESCE(l.title, ''))
                        ORDER BY l.type, l.begdate
                        SEPARATOR '\\n'
                    )
                      FROM issue_encounter AS ie
                      JOIN lists AS l ON l.id = ie.list_id
                     WHERE ie.pid = fe.pid
                       AND ie.encounter = fe.encounter
                ) AS issue_details,
                (
                    SELECT GROUP_CONCAT(
                        DISTINCT CONCAT(
                            COALESCE(NULLIF(TRIM(b.code_type), ''), 'Code'),
                            ' - ',
                            TRIM(b.code),
                            IF(NULLIF(TRIM(COALESCE(b.modifier, '')), '') IS NULL, '', CONCAT(':', TRIM(b.modifier)))
                        )
                        ORDER BY b.id
                        SEPARATOR '\\n'
                    )
                      FROM billing AS b
                     WHERE b.pid = fe.pid
                       AND b.encounter = fe.encounter
                       AND b.activity = 1
                       AND NULLIF(TRIM(COALESCE(b.code, '')), '') IS NOT NULL
                ) AS billing_codes
            $encounterFromWhere
            ORDER BY fe.date DESC, fe.id DESC
            LIMIT $pageSize OFFSET $offset
        ";
        $result = sqlStatement($query, $searchBinds);
        while ($row = sqlFetchArray($result)) {
            $rows[] = $row;
        }
    }
}

$authUser = (string)$session->get('authUser');
?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt('Patient Encounter Viewer'); ?></title>
    <?php Header::setupHeader(); ?>
    <style>
        .encounter-viewer-filter {
            max-width: 760px;
        }
        .encounter-viewer-table td {
            vertical-align: top;
        }
        .encounter-viewer-table .multiline {
            white-space: pre-line;
        }
    </style>
</head>
<body class="body_top">
<div class="container-fluid">
    <h1 class="h4"><?php echo xlt('Patient Encounter Viewer'); ?></h1>
    <p><?php echo xlt('Search for a patient to view their Visit History encounters.'); ?></p>

    <form method="get" action="patient_encounter_viewer.php" class="form-inline encounter-viewer-filter mb-3">
        <label for="patient-filter" class="mr-2"><?php echo xlt('Patient name or ID'); ?></label>
        <input
            type="search"
            class="form-control flex-grow-1 mr-2"
            id="patient-filter"
            name="patient"
            value="<?php echo attr($patientFilter); ?>"
            maxlength="100"
            autocomplete="off"
        >
        <button type="submit" class="btn btn-primary"><?php echo xlt('Search'); ?></button>
    </form>

    <?php if ($searchError !== '') { ?>
        <div class="alert alert-warning" role="alert"><?php echo text($searchError); ?></div>
    <?php } elseif ($patientFilter === '') { ?>
        <div class="alert alert-info" role="status"><?php echo xlt('Enter a patient name or ID to view encounter history.'); ?></div>
    <?php } elseif ($totalRows === 0) { ?>
        <div class="alert alert-info" role="status"><?php echo xlt('No Visit History encounters found for this patient filter.'); ?></div>
    <?php } else { ?>
        <?php
        $startRow = $offset + 1;
        $endRow = min($offset + $pageSize, $totalRows);
        $totalPages = max(1, (int)ceil($totalRows / $pageSize));
        ?>
        <div class="d-flex justify-content-between mb-2">
            <span><?php echo xlt('Showing'); ?> <?php echo text((string)$startRow); ?>–<?php echo text((string)$endRow); ?>
                <?php echo xlt('of'); ?> <?php echo text((string)$totalRows); ?></span>
        </div>
        <div class="table-responsive">
            <table class="table table-hover table-sm encounter-viewer-table">
                <thead>
                <tr>
                    <th><?php echo xlt('Patient'); ?></th>
                    <th><?php echo xlt('Date'); ?></th>
                    <th><?php echo xlt('Encounter'); ?></th>
                    <th><?php echo xlt('Issue'); ?></th>
                    <th><?php echo xlt('Reason/Form'); ?></th>
                    <th><?php echo xlt('Provider'); ?></th>
                    <th><?php echo xlt('Billing'); ?></th>
                    <th><?php echo xlt('Insurance'); ?></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row) {
                    $encounterPid = (int)$row['pid'];
                    $encounterNumber = (int)$row['encounter'];
                    $encounterTabName = 'encounter_viewer_' . $encounterPid . '_' . $encounterNumber;
                    $encounterUrl = \OpenEMR\Core\OEGlobalsBag::getInstance()->getWebRoot()
                        . '/interface/patient_file/encounter/encounter_top.php?'
                        . http_build_query([
                            'set_pid' => $encounterPid,
                            'set_encounter' => $encounterNumber,
                        ]);
                    $postCalendarCategoryAco = AclMain::fetchPostCalendarCategoryACO((int)($row['pc_catid'] ?? 0));
                    $authPostCalendarCategory = true;
                    if ($postCalendarCategoryAco) {
                        $categoryAcoParts = explode('|', (string)$postCalendarCategoryAco);
                        $authPostCalendarCategory = isset($categoryAcoParts[1])
                            && AclMain::aclCheckCore($categoryAcoParts[0], $categoryAcoParts[1]);
                    }
                    $sensitivity = (int)($row['sensitivity'] ?? 0);
                    $authSensitivity = !$sensitivity || AclMain::aclCheckCore('sensitivities', $sensitivity);
                    $authEncounterDetails = $authPostCalendarCategory && $authSensitivity;
                    $canViewBilling = ($authCodingA || ($authCoding && (string)($row['form_user'] ?? '') === $authUser))
                        && $authEncounterDetails;
                    $patientName = trim(implode(' ', array_filter([
                        trim((string)($row['fname'] ?? '')),
                        trim((string)($row['mname'] ?? '')),
                        trim((string)($row['lname'] ?? '')),
                    ], static fn($value) => $value !== '')));
                    $providerLastName = trim((string)($row['provider_lname'] ?? ''));
                    $providerGivenName = trim(
                        (string)($row['provider_fname'] ?? '') . ' ' . (string)($row['provider_mname'] ?? '')
                    );
                    $providerName = $providerLastName !== '' && $providerGivenName !== ''
                        ? $providerLastName . ', ' . $providerGivenName
                        : trim($providerLastName . ' ' . $providerGivenName);
                    $providerName = $providerName !== '' ? $providerName : 'Unknown';
                    $encounterDate = !empty($row['date']) ? date('Y-m-d', strtotime((string)$row['date'])) : '';
                    ?>
                    <tr>
                        <td><?php echo text($patientName !== '' ? $patientName : xlt('Unknown')); ?><br>
                            <small><?php echo text((string)($row['pubpid'] ?: $row['pid'])); ?></small></td>
                        <td><?php echo text($encounterDate); ?></td>
                        <td>
                            <?php if ($authEncounterDetails) { ?>
                                <a
                                    class="encounter-viewer-open"
                                    href="<?php echo attr($encounterUrl); ?>"
                                    data-tab-name="<?php echo attr($encounterTabName); ?>"
                                    aria-label="<?php echo attr(xl('Open encounter') . ' ' . $encounterNumber . ' ' . xl('in a separate tab')); ?>"
                                ><?php echo text((string)$encounterNumber); ?></a>
                            <?php } else { ?>
                                <?php echo text((string)$encounterNumber); ?>
                            <?php } ?>
                        </td>
                        <td>
                            <?php if (!$authEncounterDetails) { ?>
                                <?php echo xlt('No access'); ?>
                            <?php } elseif (trim((string)($row['issue_details'] ?? '')) === '') { ?>
                                —
                            <?php } else { ?>
                                <?php echo nl2br(text((string)$row['issue_details']), false); ?>
                            <?php } ?>
                        </td>
                        <td>
                            <?php if (!$authEncounterDetails) { ?>
                                <?php echo xlt('No access'); ?>
                            <?php } else { ?>
                                <?php echo text(trim((string)($row['reason'] ?? '')) ?: '—'); ?>
                            <?php } ?>
                        </td>
                        <td><?php echo text($providerName); ?></td>
                        <td>
                            <?php if (!$canViewBilling) { ?>
                                <?php echo xlt('No access'); ?>
                            <?php } elseif (trim((string)($row['billing_codes'] ?? '')) === '') { ?>
                                —
                            <?php } else { ?>
                                <?php echo nl2br(text((string)$row['billing_codes']), false); ?>
                            <?php } ?>
                        </td>
                        <td>
                            <?php if (!$authDemo || !$authEncounterDetails) { ?>
                                <?php echo xlt('No access'); ?>
                            <?php } else {
                                $insuranceLines = [];
                                foreach (['primary' => 'Primary', 'secondary' => 'Secondary', 'tertiary' => 'Tertiary'] as $insuranceType => $insuranceLabel) {
                                    $insurance = getInsuranceDataByDate(
                                        (int)$row['pid'],
                                        $encounterDate,
                                        $insuranceType,
                                        'ic.name as provider_name'
                                    );
                                    $insuranceName = trim((string)($insurance['provider_name'] ?? ''));
                                    if ($insuranceType === 'primary' || $insuranceName !== '') {
                                        $insuranceLines[] = xlt($insuranceLabel) . ': '
                                            . ($insuranceName !== '' ? $insuranceName : '—');
                                    }
                                }
                                ?>
                                <?php echo implode('<br>', array_map('text', $insuranceLines)); ?>
                            <?php } ?>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        </div>
        <?php if ($totalPages > 1) {
            $previousUrl = '?' . http_build_query(['patient' => $patientFilter, 'page' => $page - 1]);
            $nextUrl = '?' . http_build_query(['patient' => $patientFilter, 'page' => $page + 1]);
            ?>
            <nav aria-label="<?php echo attr(xlt('Encounter pages')); ?>" class="d-flex justify-content-between">
                <?php if ($page > 1) { ?>
                    <a class="btn btn-outline-primary btn-sm" href="<?php echo attr($previousUrl); ?>"><?php echo xlt('Previous'); ?></a>
                <?php } else { ?>
                    <span></span>
                <?php } ?>
                <span><?php echo xlt('Page'); ?> <?php echo text((string)$page); ?> <?php echo xlt('of'); ?> <?php echo text((string)$totalPages); ?></span>
                <?php if ($page < $totalPages) { ?>
                    <a class="btn btn-outline-primary btn-sm" href="<?php echo attr($nextUrl); ?>"><?php echo xlt('Next'); ?></a>
                <?php } else { ?>
                    <span></span>
                <?php } ?>
            </nav>
        <?php } ?>
    <?php } ?>
</div>
<script>
document.addEventListener('click', function (event) {
    const link = event.target.closest('.encounter-viewer-open');
    if (!link || typeof window.top.navigateTab !== 'function') {
        return;
    }

    event.preventDefault();
    const tabName = link.dataset.tabName;
    window.top.navigateTab(link.href, tabName, function () {
        window.top.activateTabByName(tabName, true);
    }, 'Loading Encounter');
});
</script>
</body>
</html>
