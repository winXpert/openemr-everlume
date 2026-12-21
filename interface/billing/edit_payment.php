<?php

/*
 * Payments can be edited here, which includes deletion of an allocation, modifying the
 * same or adding a new allocation. Log is kept for the deleted ones.
 * The functions of this class support the billing process like the script billing_process.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Eldho Chacko <eldho@zhservices.com>
 * @author    Paul Simon K <paul@zhservices.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2010 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @copyright Copyright (C) 2018-2020 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2019-2020 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020 Rod Roark <rod@sunsetsystems.com>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */


require_once("../globals.php");
require_once("../../custom/code_types.inc.php");
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\RawPostParser;
use OpenEMR\Common\Http\RawPostParserException;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\PaymentProcessing\Recorder;

$srcDir = OEGlobalsBag::getInstance()->getSrcDir();
require_once($srcDir . '/options.inc.php');

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$CountIndexAbove = 0;
$CountIndexBelow = 0;
$TypeCode = '';
$AccountCode = '';
$AdjustString = '';
$bgcolor = '';

if (!AclMain::aclCheckCore('acct', 'bill', '', 'write') && !AclMain::aclCheckCore('acct', 'eob', '', 'write')) {
    AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill or acct/eob: Confirm Payment", xl("Confirm Payment"));
}

$screen = 'edit_payment';
$isPaymentProofView = ($_GET['proof_view'] ?? '') === '1';
if ($isPaymentProofView && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    http_response_code(405);
    echo text(xlt('Payment proof is read-only.'));
    exit;
}

$recorder = new Recorder();

/** @var string|null $saveError User-visible error when the body could not be re-parsed. */
$saveError = null;

// Deletion of payment distribution code

if (isset($_POST["mode"])) {
    if ($_POST["mode"] == "DeletePaymentDistribution") {
        CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
        $DeletePaymentDistributionId = (isset($_POST['DeletePaymentDistributionId']) ? trim((string) $_POST['DeletePaymentDistributionId']) : '');
        $DeletePaymentDistributionIdArray = explode('_', $DeletePaymentDistributionId);
        $payment_id = $DeletePaymentDistributionIdArray[0];
        $PId = $DeletePaymentDistributionIdArray[1];
        $Encounter = $DeletePaymentDistributionIdArray[2];
        $Code = $DeletePaymentDistributionIdArray[3];
        $Modifier = $DeletePaymentDistributionIdArray[4];
        $Codetype = $DeletePaymentDistributionIdArray[5];
        //delete and log that action
        payment_row_modify(
            "ar_activity",
            "deleted = NOW()",
            "session_id = '" . add_escape_custom($payment_id) . "' AND " .
            "pid = '" . add_escape_custom($PId) . "' AND " .
            "(deleted IS NULL OR deleted = 0) AND " .
            "encounter = '" . add_escape_custom($Encounter) . "' AND " .
            "code_type = '" . add_escape_custom($Codetype) . "' AND " .
            "code = '" . add_escape_custom($Code) . "' AND " .
            "modifier='" . add_escape_custom($Modifier) . "'"
        );
        $Message = 'Delete';
        //------------------
        $_POST["mode"] = "searchdatabase";
    }
}

//===============================================================================
//Modify Payment Code.
//===============================================================================

// CSRF + raw-body re-parse for the two mutating modes. Done in a top
// guard block so a parser failure can fail closed: $saveError is set, the
// existing write block below short-circuits on it, and the page renders
// the banner instead of silently committing a partial post.
$paymentMode = filter_input(INPUT_POST, 'mode');
if (in_array($paymentMode, ['ModifyPayments', 'FinishPayments'], true)) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    try {
        // ModifyPayments posts one Payment$CountRow, AdjAmount$CountRow,
        // etc. set per encounter row. For patients with many encounters
        // this exceeds PHP's max_input_vars and silently truncates $_POST.
        // applyToGlobals re-parses the raw body and also rebuilds $_REQUEST
        // so loop-bound reads (CountIndexAbove/Below) see the full payload.
        RawPostParser::fromGlobals()->applyToGlobals();
    } catch (RawPostParserException $e) {
        $saveError = xl('Save did not complete: the form data could not be re-parsed. Please contact your administrator. No payments were modified.');
        ServiceContainer::getLogger()->error('raw POST parse failed', [
            'component' => 'edit_payment',
            'mode' => $paymentMode,
            'payment_id' => filter_input(INPUT_POST, 'payment_id', FILTER_VALIDATE_INT),
            'content_length' => filter_input(INPUT_SERVER, 'CONTENT_LENGTH', FILTER_VALIDATE_INT),
            'max_input_vars' => filter_var(ini_get('max_input_vars'), FILTER_VALIDATE_INT),
            'exception' => $e,
        ]);
    }
}

if ($saveError === null && isset($_POST["mode"])) {
    if ($_POST["mode"] == "ModifyPayments" || $_POST["mode"] == "FinishPayments") {
        $payment_id = $_REQUEST['payment_id'];
        //ar_session Code
        //===============================================================================
        $updatedValues = [];
        if (trim((string) $_POST['type_name']) == 'insurance') {
            $updatedValues['payer_id'] = trimPost('hidden_type_code');
            $updatedValues['patient_id'] = 0;
        } elseif (trim((string) $_POST['type_name']) == 'patient') {
            $updatedValues['payer_id'] = 0;
            $updatedValues['patient_id'] = trimPost('hidden_type_code');
        }

        $user_id = $session->get('authUserID');
        $closed = 0;
        $modified_time = date('Y-m-d H:i:s');
        $check_date = DateToYYYYMMDD(trimPost('check_date'));
        $deposit_date = DateToYYYYMMDD(trimPost('deposit_date'));
        $post_to_date = DateToYYYYMMDD(trimPost('post_to_date'));
        if ($post_to_date == '') {
            $post_to_date = date('Y-m-d');
        }

        if ($_POST['deposit_date'] == '') {
            $deposit_date = $post_to_date;
        }

        $globalReset = trimPost('global_reset');
        if ($globalReset === '-0.00') {
            $updatedValues['global_amount'] = $globalReset;
        }

        $updatedValues['user_id'] = trim((string) $user_id);
        $updatedValues['closed'] = trim($closed);
        $updatedValues['reference'] = trimPost('check_number');
        $updatedValues['check_date'] = trim((string) $check_date);
        $updatedValues['deposit_date'] = trim((string) $deposit_date);
        $updatedValues['pay_total'] = trimPost('payment_amount');
        $updatedValues['modified_time'] = trim($modified_time);
        $updatedValues['payment_type'] = trimPost('type_name');
        $updatedValues['description'] = trimPost('description');
        $updatedValues['adjustment_code'] = trimPost('adjustment_code');
        $updatedValues['post_to_date'] = trim((string) $post_to_date);
        $updatedValues['payment_method'] = trimPost('payment_method');

        // This becomes MUCH more straightforward with actual dbal, but this is
        // still safe from SQLI since the keys are all string literals.
        $updates = array_map(fn ($col): string => sprintf('`%s` = ?', $col), array_keys($updatedValues));
        $query = implode(' ', [
            'UPDATE ar_session SET',
            implode(', ', $updates),
            'WHERE session_id = ?',
        ]);
        $params = array_values($updatedValues);
        $params[] = $payment_id;
        sqlStatement($query, $params);
        //===============================================================================
        $CountIndexAbove = $_REQUEST['CountIndexAbove'];
        $CountIndexBelow = $_REQUEST['CountIndexBelow'];
        $hidden_patient_code = $_REQUEST['hidden_patient_code'];
        $user_id = $session->get('authUserID');
        $created_time = date('Y-m-d H:i:s');
        //==================================================================
        //UPDATION
        //It is done with out deleting any old entries.
        //==================================================================
        for ($CountRow = 1; $CountRow <= $CountIndexAbove; $CountRow++) {
            if (isset($_POST["HiddenEncounter$CountRow"])) {
                $where1 = "WHERE (deleted IS NULL OR deleted = 0) AND session_id = '" . add_escape_custom($payment_id) .
                    "' AND pid ='" . trim(formData("HiddenPId$CountRow")) .
                    "' AND encounter = '" . trim(formData("HiddenEncounter$CountRow")) .
                    "' AND code_type = '" . trim(formData("HiddenCodetype$CountRow")) .
                    "' AND code = '" . trim(formData("HiddenCode$CountRow")) .
                    "' AND modifier = '" . trim(formData("HiddenModifier$CountRow")) .
                    "'";

                $where = "$where1 AND pay_amount > 0";
                if (!empty($_POST["Payment$CountRow"])) {
                    if (trim((string) $_POST['type_name']) == 'insurance') {
                        if (trim((string) $_POST["HiddenIns$CountRow"]) == 1) {
                            $AccountCode = "IPP";
                        }
                        if (trim((string) $_POST["HiddenIns$CountRow"]) == 2) {
                            $AccountCode = "ISP";
                        }
                        if (trim((string) $_POST["HiddenIns$CountRow"]) == 3) {
                            $AccountCode = "ITP";
                        }
                    } elseif (trim((string) $_POST['type_name']) == 'patient') {
                        $AccountCode = "PP";
                    }
                    $resPayment = sqlStatement("SELECT * from ar_activity $where");
                    if (sqlNumRows($resPayment) > 0) {
                        sqlStatement("UPDATE ar_activity SET deleted = NOW() $where");
                    }
                    $recorder->recordActivity([
                        'patientId' => trimPost("HiddenPId$CountRow"),
                        'encounterId' => trimPost("HiddenEncounter$CountRow"),
                        'codeType' => trimPost("HiddenCodetype$CountRow"),
                        'code' => trimPost("HiddenCode$CountRow"),
                        'modifier' => trimPost("HiddenModifier$CountRow"),
                        'payerType' => trimPost("HiddenIns$CountRow"),
                        'reasonCode' => trimPost("ReasonCode$CountRow"),
                        'postUser' => trim(add_escape_custom($user_id)),
                        'sessionId' => trimPost('payment_id'),
                        'payAmount' => trimPost("Payment$CountRow"),
                        'adjustmentAmount' => '0.0',
                        'accountCode' => $AccountCode,
                    ]);
                } else {
                    sqlStatement("UPDATE ar_activity SET deleted = NOW() $where");
                }

                //==============================================================================================================================

                $where = "$where1 AND adj_amount != 0";
                if (!empty($_POST["AdjAmount$CountRow"]) && floatval($_POST["AdjAmount$CountRow"]) !== 0) {
                    if (trim((string) $_POST['type_name']) == 'insurance') {
                        $AdjustString = "Ins adjust Ins" . trim((string) $_POST["HiddenIns$CountRow"]);
                        $AccountCode = "IA";
                    } elseif (trim((string) $_POST['type_name']) == 'patient') {
                        $AdjustString = "Pt adjust";
                        $AccountCode = "PA";
                    }
                    $resPayment = sqlStatement("SELECT  * from ar_activity $where");
                    if (sqlNumRows($resPayment) > 0) {
                        sqlStatement("update ar_activity set deleted = NOW() $where");
                    }

                    $recorder->recordActivity([
                        'patientId' => trimPost("HiddenPId$CountRow"),
                        'encounterId' => trimPost("HiddenEncounter$CountRow"),
                        'codeType' => trimPost("HiddenCodetype$CountRow"),
                        'code' => trimPost("HiddenCode$CountRow"),
                        'modifier' => trimPost("HiddenModifier$CountRow"),
                        'payerType' => trimPost("HiddenIns$CountRow"),
                        'postUser' => trim(add_escape_custom($user_id)),
                        'sessionId' => trimPost('payment_id'),
                        'payAmount' => '0.0',
                        'adjustmentAmount' => trimPost("AdjAmount$CountRow"),
                        'memo' => add_escape_custom($AdjustString),
                        'accountCode' => $AccountCode,
                    ]);
                } else {
                    sqlStatement("update ar_activity set deleted = NOW() $where");
                }

                //==============================================================================================================================

                $where = "$where1 AND (memo LIKE 'Deductable%' OR memo LIKE 'Deductible%')";
                if (!empty($_POST["Deductible$CountRow"])) {
                    $resPayment = sqlStatement("SELECT  * from ar_activity $where");
                    if (sqlNumRows($resPayment) > 0) {
                        sqlStatement("update ar_activity set deleted = NOW() $where");
                    }
                    $recorder->recordActivity([
                        'patientId' => trimPost("HiddenPId$CountRow"),
                        'encounterId' => trimPost("HiddenEncounter$CountRow"),
                        'codeType' => trimPost("HiddenCodetype$CountRow"),
                        'code' => trimPost("HiddenCode$CountRow"),
                        'modifier' => trimPost("HiddenModifier$CountRow"),
                        'payerType' => trimPost("HiddenIns$CountRow"),
                        'postUser' => trim(add_escape_custom($user_id)),
                        'sessionId' => trimPost('payment_id'),
                        'payAmount' => '0.0',
                        'adjustmentAmount' => '0.0',
                        'memo' => "Deductible $" . trimPost("Deductible$CountRow"),
                        'accountCode' => "Deduct",
                    ]);
                } else {
                    sqlStatement("delete from ar_activity $where");
                }

                //==============================================================================================================================

                $where = "$where1 AND pay_amount < 0";
                if (!empty($_POST["Takeback$CountRow"])) {
                    $resPayment = sqlStatement("SELECT  * from ar_activity $where");
                    if (sqlNumRows($resPayment) > 0) {
                        sqlStatement("update ar_activity set deleted = NOW() $where");
                    }
                    $recorder->recordActivity([
                        'patientId' => trimPost("HiddenPId$CountRow"),
                        'encounterId' => trimPost("HiddenEncounter$CountRow"),
                        'codeType' => trimPost("HiddenCodetype$CountRow"),
                        'code' => trimPost("HiddenCode$CountRow"),
                        'modifier' => trimPost("HiddenModifier$CountRow"),
                        'payerType' => trimPost("HiddenIns$CountRow"),
                        'postUser' => trim(add_escape_custom($user_id)),
                        'sessionId' => trimPost('payment_id'),
                        'payAmount' => strval(floatval(trimPost("Takeback$CountRow")) * -1),
                        'adjustmentAmount' => '0.0',
                        'accountCode' => "Takeback",
                    ]);
                } else {
                    sqlStatement("delete from ar_activity $where");
                }

                //==============================================================================================================================

                $where = "$where1 AND follow_up = 'y'";
                if (isset($_POST["FollowUp$CountRow"]) && $_POST["FollowUp$CountRow"] == 'y') {
                    $resPayment = sqlStatement("SELECT  * from ar_activity $where");
                    if (sqlNumRows($resPayment) > 0) {
                        sqlStatement("update ar_activity set deleted = NOW() $where");
                    }
                    $recorder->recordActivity([
                        'patientId' => trimPost("HiddenPId$CountRow"),
                        'encounterId' => trimPost("HiddenEncounter$CountRow"),
                        'codeType' => trimPost("HiddenCodetype$CountRow"),
                        'code' => trimPost("HiddenCode$CountRow"),
                        'modifier' => trimPost("HiddenModifier$CountRow"),
                        'payerType' => trimPost("HiddenIns$CountRow"),
                        'postUser' => trim(add_escape_custom($user_id)),
                        'sessionId' => trimPost('payment_id'),
                        'payAmount' => '0.0',
                        'adjustmentAmount' => '0.0',
                        'followUp' => true,
                        'followUpNote' => trimPost("FollowUpReason$CountRow"),
                    ]);
                } else {
                    sqlStatement("delete from ar_activity $where");
                }

                //==============================================================================================================================
            } else {
                break;
            }
        }

        //=========
        //INSERTION of new entries,continuation of modification.
        //=========
        for ($CountRow = $CountIndexAbove + 1; $CountRow <= $CountIndexAbove + $CountIndexBelow; $CountRow++) {
            if (isset($_POST["HiddenEncounter$CountRow"])) {
                DistributionInsert($CountRow, $created_time, $user_id);
            } else {
                break;
            }
        }

        if ($_REQUEST['global_amount'] == 'yes') {
            sqlStatement(
                "update ar_session set global_amount=? where session_id =?",
                [(isset($_POST["HidUnappliedAmount"]) ? floatval($_POST["HidUnappliedAmount"]) : 0), $payment_id]
            );
        } elseif ($_REQUEST['global_reset'] == '-0.00') {
            sqlStatement("update ar_session set global_amount=? where session_id =?", [0, $payment_id]);
        }

        if ($_POST["mode"] == "FinishPayments") {
            $Message = 'Finish';
        }

        $_POST["mode"] = "searchdatabase";
        $Message = 'Modify';
    }
}

//==============================================================================
//Search Code
//===============================================================================
$payment_id = !empty($payment_id) ? (int) $payment_id : (int) $_REQUEST['payment_id'];

function paymentProofDenialKey(int $pid, int $encounter, int $payerType, string $code, string $modifier): string
{
    return implode('|', [
        $pid,
        $encounter,
        $payerType,
        strtoupper(trim($code)),
        strtoupper(trim($modifier)),
    ]);
}

function paymentProofDenialEntries(string $processFile): array
{
    $entries = [];
    foreach (explode(',', $processFile) as $entry) {
        if (preg_match('/^([^_]+)_([^_]*)_(CO|PR)_(\d{1,3})$/i', trim($entry), $matches)) {
            $entries[] = [
                'code' => strtoupper($matches[1]),
                'modifier' => strtoupper($matches[2]),
                'denial_code' => strtoupper($matches[3]) . '-' . $matches[4],
            ];
        }
    }

    return $entries;
}

$paymentProofDenials = [];
if ($isPaymentProofView) {
    $claimDenialRows = sqlStatement(
        "SELECT DISTINCT c.patient_id AS pid, c.encounter_id AS encounter, " .
        "COALESCE(c.payer_type, 0) AS payer_type, c.version, " .
        "c.process_file AS claim_process_file, b.process_file AS billing_process_file " .
        "FROM ar_activity AS pa " .
        "JOIN billing AS b ON b.pid = pa.pid AND b.encounter = pa.encounter AND b.activity = 1 " .
        "AND (COALESCE(pa.code_type, '') = '' OR b.code_type = pa.code_type) " .
        "AND COALESCE(b.code, '') = COALESCE(pa.code, '') " .
        "AND COALESCE(b.modifier, '') = COALESCE(pa.modifier, '') " .
        "JOIN claims AS c ON c.patient_id = pa.pid AND c.encounter_id = pa.encounter " .
        "AND COALESCE(c.payer_type, 0) = COALESCE(pa.payer_type, 0) " .
        "WHERE pa.session_id = ? AND (pa.deleted IS NULL OR pa.deleted = 0) " .
        "AND (c.status = 7 OR b.bill_process = 7) " .
        "ORDER BY c.patient_id, c.encounter_id, c.payer_type, c.version DESC",
        [$payment_id]
    );
    while ($claimDenialRow = sqlFetchArray($claimDenialRows)) {
        $claimVersion = (int)$claimDenialRow['version'];
        foreach (['claim_process_file', 'billing_process_file'] as $processFileField) {
            foreach (paymentProofDenialEntries((string)($claimDenialRow[$processFileField] ?? '')) as $denialEntry) {
                $denialKey = paymentProofDenialKey(
                    (int)$claimDenialRow['pid'],
                    (int)$claimDenialRow['encounter'],
                    (int)$claimDenialRow['payer_type'],
                    $denialEntry['code'],
                    $denialEntry['modifier']
                );
                if (!isset($paymentProofDenials[$denialKey]) || $claimVersion > $paymentProofDenials[$denialKey]['version']) {
                    $paymentProofDenials[$denialKey] = [
                        'version' => $claimVersion,
                        'codes' => [],
                    ];
                }
                if ($claimVersion === $paymentProofDenials[$denialKey]['version']) {
                    $paymentProofDenials[$denialKey]['codes'][$denialEntry['denial_code']] = $denialEntry['denial_code'];
                }
            }
        }
    }
}

$paymentProofContext = null;
$focusPatientId = filter_input(INPUT_GET, 'focus_pid', FILTER_VALIDATE_INT);
$focusEncounter = filter_input(INPUT_GET, 'focus_encounter', FILTER_VALIDATE_INT);
$focusPayerType = filter_input(INPUT_GET, 'focus_payer_type', FILTER_VALIDATE_INT);
$focusPayerType = $focusPayerType === false || $focusPayerType === null ? 0 : $focusPayerType;
$focusCodeType = trim((string)($_GET['focus_code_type'] ?? ''));
$focusCode = trim((string)($_GET['focus_code'] ?? ''));
$focusModifier = trim((string)($_GET['focus_modifier'] ?? ''));
if ($focusPatientId > 0 && $focusEncounter > 0) {
    $focusEncounterAllocation = sqlQuery(
        "SELECT SUM(pay_amount) AS encounter_payment, COUNT(*) AS line_count " .
        "FROM ar_activity WHERE session_id = ? AND pid = ? AND encounter = ? " .
        "AND COALESCE(payer_type, 0) = ? " .
        "AND (deleted IS NULL OR deleted = 0)",
        [$payment_id, $focusPatientId, $focusEncounter, $focusPayerType]
    );
    if ((int)($focusEncounterAllocation['line_count'] ?? 0) > 0) {
        $focusServiceAllocation = null;
        if ($focusCode !== '') {
            $focusServiceAllocation = sqlQuery(
                "SELECT SUM(pay_amount) AS service_payment, COUNT(*) AS line_count FROM ar_activity " .
                "WHERE session_id = ? AND pid = ? AND encounter = ? AND COALESCE(payer_type, 0) = ? " .
                "AND COALESCE(code_type, '') = ? AND COALESCE(code, '') = ? AND COALESCE(modifier, '') = ? " .
                "AND (deleted IS NULL OR deleted = 0)",
                [$payment_id, $focusPatientId, $focusEncounter, $focusPayerType, $focusCodeType, $focusCode, $focusModifier]
            );
        }
        if ($focusServiceAllocation === null || (int)($focusServiceAllocation['line_count'] ?? 0) > 0) {
            $paymentProofContext = [
                'pid' => $focusPatientId,
                'encounter' => $focusEncounter,
                'payer_type' => $focusPayerType,
                'code_type' => $focusCodeType,
                'code' => $focusCode,
                'modifier' => $focusModifier,
                'encounter_payment' => (float)($focusEncounterAllocation['encounter_payment'] ?? 0),
                'service_payment' => $focusServiceAllocation === null
                    ? null
                    : (float)($focusServiceAllocation['service_payment'] ?? 0),
            ];
        }
    }
}
$paymentProofDistributionFilter = '';
$paymentProofDistributionBinds = [$payment_id];
if ($isPaymentProofView && $focusPatientId > 0 && $focusEncounter > 0 && $focusCode !== '') {
    $paymentProofDistributionFilter = " AND pid = ? AND encounter = ? AND COALESCE(payer_type, 0) = ? " .
        "AND COALESCE(code_type, '') = ? AND COALESCE(code, '') = ? AND COALESCE(modifier, '') = ?";
    array_push(
        $paymentProofDistributionBinds,
        $focusPatientId,
        $focusEncounter,
        $focusPayerType,
        $focusCodeType,
        $focusCode,
        $focusModifier
    );
}
$ResultSearchSub = sqlStatement(
    "SELECT DISTINCT encounter, code_type, code, modifier, pid " .
    "FROM ar_activity WHERE (deleted IS NULL OR deleted = 0) AND session_id = ? " .
    $paymentProofDistributionFilter . " ORDER BY pid, encounter, code, modifier",
    $paymentProofDistributionBinds
);

//==============================================================================

//==============================================================================
//===============================================================================
?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt('Confirm Payment'); ?></title>
    <?php Header::setupHeader(['datetime-picker', 'common']); ?>

    <script>
    const mypcc = '1';
    </script>
    <?php include_once(OEGlobalsBag::getInstance()->getSrcDir() . "/payment_jav.inc.php"); ?>
    <?php include_once(OEGlobalsBag::getInstance()->getSrcDir() . "/ajax/payment_ajax_jav.inc.php"); ?>
    <script>
        function ModifyPayments() {//Used while modifying the allocation
            if (!FormValidations())//FormValidations contains the form checks
            {
                return false;
            }
            if (CompletlyBlankAbove())//The distribution rows already in the database are checked.
            {
                alert(<?php echo xlj('None of the Top Distribution Row Can be Completely Blank.'); ?> +"\n" + <?php echo xlj('Use Delete Option to Remove.'); ?>);
                return false;
            }
    if (!CheckPayingEntityAndDistributionPostFor()) {
        //Ensures that Insurance payment is distributed under Ins1,Ins2,Ins3 and Patient paymentat under Pat.
                return false;
            }
    if (CompletlyBlankBelow()) {
        //The newly added distribution rows are checked.
                alert(<?php echo xlj('Fill any of the Below Row.'); ?>);
                return false;
            }
    let PostValue = CheckUnappliedAmount();//Decides TdUnappliedAmount >0, or <0 or =0
            if (PostValue == 1) {
                alert(<?php echo xlj('Cannot Modify Payments.Undistributed is Negative.'); ?>);
                return false;
            }
            dialog.confirm(<?php echo xlj('Would you like to Modify Payments?'); ?>).then(returned => {
                if (returned === true) {
                    document.getElementById('mode').value = 'ModifyPayments';
                    top.restoreSession();
                    document.forms[0].submit();
                } else {
                    dialog.close();
                    return false;
                }
            });
        }

        function FinishPayments() {
            if (!FormValidations())//FormValidations contains the form checks
            {
                return false;
            }
            if (CompletlyBlankAbove())//The distribution rows already in the database are checked.
            {
                alert(<?php echo xlj('None of the Top Distribution Row Can be Completely Blank.'); ?> +"\n" + <?php echo xlj('Use Delete Option to Remove.'); ?>);
                return false;
            }
            if (!CheckPayingEntityAndDistributionPostFor())//Ensures that Insurance payment is distributed under Ins1,Ins2,Ins3 and Patient paymentat under Pat.
            {
                return false;
            }
            if (CompletlyBlankBelow())//The newly added distribution rows are checked.
            {
                alert(<?php echo xlj('Fill any of the Below Row.'); ?>);
                return false;
            }
    let PostValue = CheckUnappliedAmount();//Decides TdUnappliedAmount >0, or <0 or =0
            if (PostValue == 1) {
                alert(<?php echo xlj('Cannot Modify Payments.Undistributed is Negative.'); ?>);
                return false;
            }
            if (PostValue == 2) {
                if (confirm(<?php echo xlj('Would you like to Modify and Finish Payments?'); ?>)) {
                    UnappliedAmount = document.getElementById('TdUnappliedAmount').innerHTML * 1;
                    if (confirm(<?php echo xlj('Undistributed is'); ?> +' ' + UnappliedAmount + '.' + '\n' + <?php echo xlj('Would you like the balance amount to apply to Global Account?'); ?>)) {
                        document.getElementById('mode').value = 'FinishPayments';
                        document.getElementById('global_amount').value = 'yes';
                        top.restoreSession();
                        document.forms[0].submit();
                    } else {
                        document.getElementById('mode').value = 'FinishPayments';
                        top.restoreSession();
                        document.forms[0].submit();
                    }
                } else
                    return false;
            } else {
                if (confirm(<?php echo xlj('Would you like to Modify and Finish Payments?'); ?>)) {
                    document.getElementById('mode').value = 'FinishPayments';
                    top.restoreSession();
                    document.forms[0].submit();
                } else
                    return false;
            }

        }

        function CompletlyBlankAbove() {//The distribution rows already in the database are checked.
            //It is not allowed to be made completely empty.If needed delete option need to be used.
    let CountIndexAbove = document.getElementById('CountIndexAbove').value * 1;
            for (RowCount = 1; RowCount <= CountIndexAbove; RowCount++) {
                if (document.getElementById('Allowed' + RowCount).value == '' && document.getElementById('Payment' + RowCount).value == '' && document.getElementById('AdjAmount' + RowCount).value == '' && document.getElementById('Deductible' + RowCount).value == '' && document.getElementById('Takeback' + RowCount).value == '' && document.getElementById('FollowUp' + RowCount).checked == false) {
                    return true;
                }
            }
            return false;
        }

        function CompletlyBlankBelow() {//The newly added distribution rows are checked.
            //It is not allowed to be made completely empty.
    let CountIndexAbove = document.getElementById('CountIndexAbove').value * 1;
    let CountIndexBelow = document.getElementById('CountIndexBelow').value * 1;
            if (CountIndexBelow == 0)
                return false;
            for (RowCount = CountIndexAbove + 1; RowCount <= CountIndexAbove + CountIndexBelow; RowCount++) {
                if (document.getElementById('Allowed' + RowCount).value == '' && document.getElementById('Payment' + RowCount).value == '' && document.getElementById('AdjAmount' + RowCount).value == '' && document.getElementById('Deductible' + RowCount).value == '' && document.getElementById('Takeback' + RowCount).value == '' && document.getElementById('FollowUp' + RowCount).checked == false) {

                } else
                    return false;
            }
            return true;
        }

        function OnloadAction() {//Displays message while loading after some action.
    let after_value = document.getElementById('ActionStatus').value;
            if (after_value == 'Delete') {
                alert(<?php echo xlj('Successfully Deleted'); ?>);
                return true;
            }
            if (after_value == 'Modify' || after_value == 'Finish') {
                alert(<?php echo xlj('Successfully Modified'); ?>);
                return true;
            }
            after_value = document.getElementById('after_value').value;
    let payment_id = document.getElementById('payment_id').value;
            if (after_value == 'distribute') {
            } else if (after_value == 'new_payment') {
                if (document.getElementById('TablePatientPortion')) {
                    document.getElementById('TablePatientPortion').style.display = 'none';
                }
                if (confirm(<?php echo xlj('Successfully Saved.Would you like to Distribute?'); ?>)) {
                    if (document.getElementById('TablePatientPortion')) {
                        document.getElementById('TablePatientPortion').style.display = '';
                    }
                }
            }

        }

        function DeletePaymentDistribution(DeleteId) {//Confirms deletion of payment distribution.
            if (confirm(<?php echo xlj('Would you like to Delete Payment Distribution?'); ?>)) {
                document.getElementById('mode').value = 'DeletePaymentDistribution';
                document.getElementById('DeletePaymentDistributionId').value = DeleteId;
                top.restoreSession();
                document.forms[0].submit();
            } else
                return false;
        }

        //========================================================================================

        $(function () {
            $('.datepicker').datetimepicker({
                <?php $datetimepicker_timepicker = false; ?>
                <?php $datetimepicker_showseconds = false; ?>
                <?php $datetimepicker_formatInput = true; ?>
                <?php require(OEGlobalsBag::getInstance()->getSrcDir() . '/js/xl/jquery-datetimepicker-2-5-4.js.php'); ?>
                <?php // can add any additional javascript settings to datetimepicker here; need to prepend first setting with a comma ?>
            });
        });

        document.onclick = HideTheAjaxDivs;
    </script>
    <style>
        .amt_input {
            max-width: 75px;
        }
        .bottom {
            border-bottom: 1px solid var(--black);
        }

        .top {
            border-top: 1px solid var(--black);
        }

        .left {
            border-left: 1px solid var(--black);
        }

        .right {
            border-right: 1px solid var(--black);
        }

        .form-group {
            margin-bottom: 5px;
        }

        legend {
            border-bottom: 2px solid #E5E5E5;
            background: #E5E5E5;
            padding-left: 10px;
        }

        .form-horizontal .control-label {
            padding-top: 2px;
        }

        fieldset {
            border-color: #68171A !important;
            background-color: #f2f2f2;
            margin-bottom: 10px;
            padding-bottom: 15px;
        }

        @media only screen and (max-width: 768px) {
            [class*="col-"] {
                width: 100%;
                text-align: left !important;
            }
        }
    </style>
    <?php Header::setupHeader(['datetime-picker', 'common']); ?>
</head>
<body class="body_top" <?php echo $isPaymentProofView ? '' : 'onload="OnloadAction()"'; ?>>
    <div class="container-fluid">
        <?php if ($saveError !== null) { ?>
            <div class="alert alert-danger m-2" role="alert" id="payment-save-error">
                <?php echo text($saveError); ?>
            </div>
        <?php } ?>
        <?php
        if (($_REQUEST['ParentPage'] ?? '') == 'new_payment') {
            ?>
            <div class="row">
                <div class="col-12">
                    <h2><?php echo xlt('Payments'); ?></h2>
                </div>
            </div>
            <div class="row">
                <div class="col-sm-12">
                    <nav class="navbar navbar-nav navbar-expand-md navbar-light text-body bg-light static-top">
                        <button class="navbar-toggler icon-bar" data-target="#myNavbar" data-toggle="collapse" type="button"><span class="navbar-toggler-icon"></span></button>
                        <div class="collapse navbar-collapse" id="myNavbar">
                            <ul class="navbar-nav mr-auto">
                                <li class="nav-item active">
                                    <a class="nav-link font-weight-bold" href='new_payment.php'><?php echo xlt('New Payment'); ?></a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link font-weight-bold" href='search_payments.php'><?php echo xlt('Search Payment'); ?></a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link font-weight-bold" href='era_payments.php'><?php echo xlt('ERA Posting'); ?></a>
                                </li>
                            </ul>
                        </div>
                    </nav>
                </div>
            </div>
            <?php
        }
        ?>
        <?php
        $onclick = empty($payment_id) ? "top.restoreSession();return SavePayment();" : "return false;";
        ?>
        <?php if (!$isPaymentProofView) { ?>
            <form class="form" name='new_payment' method='post' action="edit_payment.php" onsubmit='<?php echo $onclick; ?>'>
                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken(session: $session)); ?>" />
        <?php } ?>
            <?php
            if (!empty($payment_id)) { ?>
            <fieldset>
                <?php
                require_once("payment_master.inc.php");  //Check/cash details are entered here.
                ?>
                <?php if ($isPaymentProofView && $focusPatientId > 0 && $focusEncounter > 0 && $focusCode !== '' && $paymentProofContext === null) { ?>
                    <div class="alert alert-warning mt-2" role="alert">
                        <?php echo xlt('No matching payment allocation was found for this encounter and service.'); ?>
                    </div>
                <?php } ?>
                <?php if ($paymentProofContext !== null) { ?>
                    <div class="alert alert-info mt-2" role="status" id="payment-proof-context">
                        <strong><?php echo xlt('Allocation for encounter'); ?> #<?php echo text((string)$paymentProofContext['encounter']); ?>:
                            $<?php echo text(number_format($paymentProofContext['encounter_payment'], 2)); ?></strong>
                        <?php if ($paymentProofContext['service_payment'] !== null) { ?>
                            <br><?php echo xlt('For service'); ?> <?php echo text($paymentProofContext['code'] . ($paymentProofContext['modifier'] !== '' ? '-' . $paymentProofContext['modifier'] : '')); ?>:
                            $<?php echo text(number_format($paymentProofContext['service_payment'], 2)); ?>
                        <?php } ?>
                        <br><small><?php echo xlt("Payment Amount is the full payment-session total and may cover multiple encounters; the amount above is this encounter's allocation."); ?></small>
                    </div>
                <?php } ?>
                <?php }//End of if($payment_id*1>0) ?>
                <?php
                if (!empty($payment_id)) {//Distribution rows already in the database are displayed.
                    ?>
                    <?php //
                    $resCount = sqlStatement(
                        "SELECT DISTINCT encounter, code_type, code, modifier FROM ar_activity " .
                        "WHERE (deleted IS NULL OR deleted = 0) AND session_id = ? " .
                        $paymentProofDistributionFilter,
                        $paymentProofDistributionBinds
                    );
                    $TotalRows = sqlNumRows($resCount);
                    $Table = '';
                    $CountPatient = 0;
                    $CountIndex = 0;
                    $CountIndexAbove = 0;
                    $paymenttot = 0;
                    $adjamttot = 0;
                    $deductibletot = 0;
                    $takebacktot = 0;
                    $allowedtot = 0;
                    if ($RowSearchSub = sqlFetchArray($ResultSearchSub)) {
                        do {
                            $CountPatient++;
                            $PId = $RowSearchSub['pid'];
                            $EncounterMaster = $RowSearchSub['encounter'];
                            // Only use the code_type in the queries below if it is specified in the ar_activity table.
                            // If it is not specified in the ar_activity table, also note it is not requested from the
                            // billing table in below query, thus making it blank in all queries below in this script.
                            $CodetypeMaster = $RowSearchSub['code_type'];
                            $sql_select_part_codetype = "";
                            $sql_where_part_codetype = "";
                            if (!empty($CodetypeMaster)) {
                                $sql_select_part_codetype = "billing.code_type,";
                                $sql_where_part_codetype = "and billing.code_type ='" . add_escape_custom($CodetypeMaster) . "'";
                            }
                            $CodeMaster = $RowSearchSub['code'];
                            $ModifierMaster = $RowSearchSub['modifier'];
                            $res = sqlStatement("SELECT fname,lname,mname FROM patient_data where pid =?", [$PId]);
                            $row = sqlFetchArray($res);
                            $fname = $row['fname'];
                            $lname = $row['lname'];
                            $mname = $row['mname'];
                            $NameDB = $lname . ' ' . $fname . ' ' . $mname;
                            $ResultSearch = sqlStatement("SELECT billing.id,last_level_closed,billing.encounter,form_encounter.`date`,$sql_select_part_codetype billing.code,billing.modifier,fee
                             FROM billing ,form_encounter
                             where billing.encounter=form_encounter.encounter and billing.pid=form_encounter.pid and
                             code_type !='ICD9' and  code_type !='COPAY' and billing.activity !=0 and
                             form_encounter.pid ='" . add_escape_custom($PId) . "' and billing.pid ='" . add_escape_custom($PId) . "' and billing.encounter ='" . add_escape_custom($EncounterMaster) . "'
                             $sql_where_part_codetype
                             and billing.code ='" . add_escape_custom($CodeMaster) . "'
                             and billing.modifier ='" . add_escape_custom($ModifierMaster) . "'
                             ORDER BY form_encounter.`date`,form_encounter.encounter,billing.code,billing.modifier");
                            if (sqlNumRows($ResultSearch) > 0) {
                                if ($Table !== 'yes') {
                                    $Table = 'yes';
                                    ?>
                                    <br /><br />
                                    <div class="row" id="tableRow">
                                    <legend><?php echo xlt($isPaymentProofView && $paymentProofContext !== null ? 'Focused Allocation' : 'Distributed Edits') ?></legend>
                                    <div class="table-responsive-lg">
                                    <table class="table table-sm table-bordered table-light" id="TableDistributedEdit" >
                                    <thead class="bg-dark text-light">
                                    <tr>
                                        <th>&nbsp;</th>
                                        <th><?php echo xlt('Patient Name'); ?></th>
                                        <th><?php echo xlt('Post For'); ?></th>
                                        <th><?php echo xlt('Service Date'); ?></th>
                                        <th><?php echo xlt('Enc#'); ?></th>
                                        <th><?php echo xlt('Code'); ?></th>
                                        <?php if ($isPaymentProofView) { ?>
                                            <th><?php echo xlt('Claim / Denial Code'); ?></th>
                                        <?php } ?>
                                        <th><?php echo xlt('Charge'); ?></th>
                                        <th><?php echo xlt('Copay'); ?></th>
                                        <th><?php echo xlt('Bal-Due'); ?></th>
                                        <th><?php echo xlt('Allowed(c)'); ?></th><!-- (c) means it is calculated.Not stored one. -->
                                        <th><?php echo xlt('Payment'); ?></th>
                                        <th><?php echo xlt('Adj Amount'); ?></th>
                                        <th><?php echo xlt('Deductible'); ?></th>
                                        <th><?php echo xlt('Takeback'); ?></th>
                                        <th><?php echo xlt('MSP'); ?></th>
                                        <th><?php echo xlt('Resn'); ?></th>
                                        <th><?php echo xlt('Follow Up Reason'); ?></th>
                                    </tr>
                                    </thead>
                                <?php }
                                while ($RowSearch = sqlFetchArray($ResultSearch)) {
                                    $CountIndex++;
                                    $CountIndexAbove++;
                                    $ServiceDateArray = explode(' ', (string) $RowSearch['date']);
                                    $ServiceDate = oeFormatShortDate($ServiceDateArray[0]);
                                    $Codetype = $RowSearch['code_type'];
                                    $Code = $RowSearch['code'];
                                    $Modifier = $RowSearch['modifier'];
                                    $ModifierString = $Modifier != '' ? ", $Modifier" : "";
                                    $Fee = $RowSearch['fee'];
                                    $Encounter = $RowSearch['encounter'];

                                    $resPayer = sqlStatement(
                                        "SELECT payer_type FROM ar_activity WHERE " .
                                        "(deleted IS NULL OR deleted = 0) AND session_id = ? AND pid = ? AND encounter = ? " .
                                        "AND code_type = ? AND code = ? AND modifier = ?",
                                        [$payment_id, $PId, $Encounter, $Codetype, $Code, $Modifier]
                                    );
                                    $rowPayer = sqlFetchArray($resPayer);
                                    $Ins = $rowPayer['payer_type'];
                                    $claimDenialKey = paymentProofDenialKey(
                                        (int)$PId,
                                        (int)$Encounter,
                                        (int)$Ins,
                                        (string)$Code,
                                        (string)$Modifier
                                    );
                                    $claimDenialInfo = $paymentProofDenials[$claimDenialKey] ?? null;

                                    //Always associating the copay to a particular charge.
                                    $BillingId = $RowSearch['id'];
                                    $resId = sqlStatement("SELECT id FROM billing where code_type != 'ICD9' and code_type != 'COPAY' and
                                    pid =? and encounter =? and billing.activity!=0 order by id", [$PId, $Encounter]);
                                    $rowId = sqlFetchArray($resId);
                                    $Id = $rowId['id'];

                                    if ($BillingId != $Id) {//multiple cpt in single encounter
                                        $Copay = 0.00;
                                    } else {
                                        $resCopay = sqlStatement("SELECT sum(fee) as copay FROM billing where
                                    code_type='COPAY' and pid =? and encounter =? and billing.activity!=0", [$PId, $Encounter]);
                                        $rowCopay = sqlFetchArray($resCopay);
                                        $Copay = $rowCopay['copay'] * -1;

                                        $resMoneyGot = sqlStatement(
                                            "SELECT sum(pay_amount) AS PatientPay FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? and encounter = ? AND " .
                                            "payer_type = 0 AND account_code = 'PCP'",
                                            [$PId, $Encounter]
                                        ); //new fees screen copay gives account_code='PCP'
                                        $rowMoneyGot = sqlFetchArray($resMoneyGot);
                                        $PatientPay = $rowMoneyGot['PatientPay'];

                                        $Copay += $PatientPay;
                                    }

                                    //For calculating Remainder
                                    if ($Ins == 0) {//Fetch all values
                                        $resMoneyGot = sqlStatement(
                                            "SELECT sum(pay_amount) as MoneyGot FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? and code_type = ? AND code = ? AND " .
                                            "modifier = ? AND encounter = ? AND " .
                                            "!(payer_type = 0 AND account_code = 'PCP')",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter]
                                        );
                                        //new fees screen copay gives account_code='PCP'
                                        $rowMoneyGot = sqlFetchArray($resMoneyGot);
                                        $MoneyGot = $rowMoneyGot['MoneyGot'];

                                        $resMoneyAdjusted = sqlStatement(
                                            "SELECT sum(adj_amount) AS MoneyAdjusted FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? and code_type = ? and code = ? AND " .
                                            "modifier = ? AND encounter = ?",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter]
                                        );
                                        $rowMoneyAdjusted = sqlFetchArray($resMoneyAdjusted);
                                        $MoneyAdjusted = $rowMoneyAdjusted['MoneyAdjusted'];
                                    } else {
                                        // Get the highest sequence_no for this session to calculate running totals.
                                        // Handles cases where primary or other payers submit additional payments.
                                        $resSequence = sqlStatement("SELECT sequence_no from ar_activity where session_id=? and
                                    pid=? and encounter=? order by sequence_no desc ", [$payment_id, $PId, $Encounter]);
                                        $rowSequence = sqlFetchArray($resSequence);
                                        $Sequence = $rowSequence['sequence_no'];

                                        $resMoneyGot = sqlStatement(
                                            "SELECT sum(pay_amount) as MoneyGot FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? and code_type = ? AND code = ? AND " .
                                            "modifier = ? and encounter = ? AND " .
                                            "payer_type > 0 and payer_type <= ? and sequence_no <= ?",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter, $Ins, $Sequence]
                                        );
                                        $rowMoneyGot = sqlFetchArray($resMoneyGot);
                                        $MoneyGot = $rowMoneyGot['MoneyGot'];

                                        $resMoneyAdjusted = sqlStatement(
                                            "SELECT sum(adj_amount) AS MoneyAdjusted FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? and code_type = ? and code = ? AND " .
                                            "modifier = ? AND encounter = ? AND payer_type > 0 AND " .
                                            "payer_type <= ? and sequence_no <= ?",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter, $Ins, $Sequence]
                                        );
                                        $rowMoneyAdjusted = sqlFetchArray($resMoneyAdjusted);
                                        $MoneyAdjusted = $rowMoneyAdjusted['MoneyAdjusted'];
                                    }
                                    $Remainder = $Fee - $Copay - $MoneyGot - $MoneyAdjusted;
                                    //For calculating RemainderJS.Used while restoring back the values.
                                    if ($Ins == 0) {//Got just before Patient
                                        $resMoneyGot = sqlStatement(
                                            "SELECT sum(pay_amount) AS MoneyGot FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? AND code_type = ? AND code = ? AND " .
                                            "modifier = ? AND encounter = ? and payer_type != 0",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter]
                                        );
                                        $rowMoneyGot = sqlFetchArray($resMoneyGot);
                                        $MoneyGot = $rowMoneyGot['MoneyGot'];

                                        $resMoneyAdjusted = sqlStatement(
                                            "SELECT sum(adj_amount) AS MoneyAdjusted FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? AND code_type = ? AND code = ? AND " .
                                            "modifier = ? and encounter = ? and payer_type != 0",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter]
                                        );
                                        $rowMoneyAdjusted = sqlFetchArray($resMoneyAdjusted);
                                        $MoneyAdjusted = $rowMoneyAdjusted['MoneyAdjusted'];
                                    } else {
                                        // Get the lowest sequence_no for this session to calculate totals from the start.
                                        // Handles cases where primary or other payers submit additional payments.
                                        $resSequence = sqlStatement(
                                            "SELECT sequence_no FROM ar_activity WHERE " .
                                            "session_id = ? AND (deleted IS NULL OR deleted = 0) AND pid = ? AND encounter = ? " .
                                            "order by sequence_no",
                                            [$payment_id, $PId, $Encounter]
                                        );
                                        $rowSequence = sqlFetchArray($resSequence);
                                        $Sequence = $rowSequence['sequence_no'];

                                        $resMoneyGot = sqlStatement(
                                            "SELECT sum(pay_amount) as MoneyGot FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? AND code_type = ? AND code = ? " .
                                            "AND modifier = ? AND encounter = ? AND payer_type > 0 AND " .
                                            "payer_type <= ? AND sequence_no < ?",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter, $Ins, $Sequence]
                                        );
                                        $rowMoneyGot = sqlFetchArray($resMoneyGot);
                                        $MoneyGot = $rowMoneyGot['MoneyGot'];

                                        $resMoneyAdjusted = sqlStatement(
                                            "SELECT sum(adj_amount) as MoneyAdjusted FROM ar_activity WHERE " .
                                            "(deleted IS NULL OR deleted = 0) AND pid = ? and code_type = ? and code = ? AND " .
                                            "modifier = ? AND encounter = ? AND payer_type <= ? AND sequence_no < ?",
                                            [$PId, $Codetype, $Code, $Modifier, $Encounter, $Ins, $Sequence]
                                        );
                                        $rowMoneyAdjusted = sqlFetchArray($resMoneyAdjusted);
                                        $MoneyAdjusted = $rowMoneyAdjusted['MoneyAdjusted'];
                                    }
                                    //Stored in hidden so that can be used while restoring back the values.
                                    $RemainderJS = $Fee - $Copay - $MoneyGot - $MoneyAdjusted;

                                    $resPayment = sqlStatement(
                                        "SELECT pay_amount FROM ar_activity WHERE " .
                                        "(deleted IS NULL OR deleted = 0) AND session_id=? AND pid = ? AND encounter = ? AND " .
                                        "code_type = ? AND code = ? AND modifier = ? AND pay_amount > 0",
                                        [$payment_id, $PId, $Encounter, $Codetype, $Code, $Modifier]
                                    );
                                    $rowPayment = sqlFetchArray($resPayment);
                                    $PaymentDB = floatval($rowPayment['pay_amount'] ?? null);

                                    $resPayment = sqlStatement(
                                        "SELECT pay_amount FROM ar_activity WHERE " .
                                        "(deleted IS NULL OR deleted = 0) AND session_id = ? AND pid = ? AND encounter = ? AND " .
                                        "code_type = ? AND code = ? AND modifier = ? AND pay_amount < 0",
                                        [$payment_id, $PId, $Encounter, $Codetype, $Code, $Modifier]
                                    );
                                    $rowPayment = sqlFetchArray($resPayment);
                                    $TakebackDB = floatval($rowPayment['pay_amount'] ?? null);

                                    $resPayment = sqlStatement(
                                        "SELECT adj_amount FROM ar_activity WHERE " .
                                        "(deleted IS NULL OR deleted = 0) AND session_id = ? AND pid = ? AND encounter = ? AND " .
                                        "code_type = ? AND code = ? AND modifier = ? AND adj_amount != 0",
                                        [$payment_id, $PId, $Encounter, $Codetype, $Code, $Modifier]
                                    );
                                    $rowPayment = sqlFetchArray($resPayment);
                                    $AdjAmountDB = floatval($rowPayment['adj_amount'] ?? null);

                                    $resPayment = sqlStatement(
                                        "SELECT memo FROM ar_activity WHERE " .
                                        "(deleted IS NULL OR deleted = 0) AND session_id = ? AND pid = ? AND encounter = ? AND " .
                                        "code_type = ? AND code = ? AND modifier = ? AND " .
                                        "(memo LIKE 'Deductable%' OR memo LIKE 'Deductible%')",
                                        [$payment_id, $PId, $Encounter, $Codetype, $Code, $Modifier]
                                    );
                                    $rowPayment = sqlFetchArray($resPayment);
                                    $DeductibleDB = $rowPayment['memo'] ?? '';
                                    $DeductibleDB = str_replace('Deductable $', '', $DeductibleDB);
                                    $DeductibleDB = str_replace('Deductible $', '', $DeductibleDB);

                                    $resPayment = sqlStatement(
                                        "SELECT follow_up, follow_up_note FROM ar_activity WHERE " .
                                        "(deleted IS NULL OR deleted = 0) AND session_id = ? AND pid = ? AND encounter = ? AND " .
                                        "code_type = ? AND code = ? AND modifier = ? AND follow_up = 'y'",
                                        [$payment_id, $PId, $Encounter, $Codetype, $Code, $Modifier]
                                    );
                                    $rowPayment = sqlFetchArray($resPayment);
                                    $FollowUpDB = $rowPayment['follow_up'] ?? '';
                                    $FollowUpReasonDB = $rowPayment['follow_up_note'] ?? '';

                                    $resPayment = sqlStatement(
                                        "SELECT reason_code FROM ar_activity WHERE " .
                                        "(deleted IS NULL OR deleted = 0) AND session_id = ? AND pid = ? AND encounter = ? AND " .
                                        "code_type = ? AND code = ? AND modifier = ?",
                                        [$payment_id, $PId, $Encounter, $Codetype, $Code, $Modifier]
                                    );
                                    $rowPayment = sqlFetchArray($resPayment);
                                    $ReasonCodeDB = $rowPayment['reason_code'];

                                    $AllowedDB = $Ins == 1 ? number_format($Fee - floatval($AdjAmountDB), 2) : 0;

                                    if ($Ins == 1) {
                                        $bgcolor = '#ddddff';
                                    } elseif ($Ins == 2) {
                                        $bgcolor = '#ffdddd';
                                    } elseif ($Ins == 3) {
                                        $bgcolor = '#F2F1BC';
                                    } elseif ($Ins == 0) {
                                        $bgcolor = '#AAFFFF';
                                    }
                                    $paymenttot += floatval($PaymentDB);
                                    $adjamttot += floatval($AdjAmountDB);
                                    $deductibletot += floatval($DeductibleDB);
                                    $takebacktot += floatval($TakebackDB);
                                    $allowedtot += floatval($AllowedDB);
                                    ?>

                                <?php
                                $isPaymentProofFocusedRow = $paymentProofContext !== null
                                    && (int)$PId === $paymentProofContext['pid']
                                    && (int)$Encounter === $paymentProofContext['encounter']
                                    && $Code === $paymentProofContext['code']
                                    && $Modifier === $paymentProofContext['modifier'];
                                ?>
                                <tr class="border-dark text<?php echo $isPaymentProofFocusedRow ? ' table-warning payment-proof-focused' : ''; ?>" bgcolor='<?php echo attr($bgcolor); ?>' id="trCharges<?php echo attr($CountIndex); ?>">
                                    <td align="left">
                                        <?php if (!$isPaymentProofView) { ?>
                                            <a href="#" onclick="javascript:return DeletePaymentDistribution(<?php echo attr_js($payment_id . '_' . $PId . '_' . $Encounter . '_' . $Code . '_' . $Modifier . '_' . $Codetype); ?>);"><img border="0" src="../pic/Delete.gif"></a>
                                        <?php } ?>
                                    </td>
                                    <td align="left">
                                        <?php echo text($NameDB); ?><?php if (!$isPaymentProofView) { ?><input name="HiddenPId<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($PId); ?>" /><?php } ?>
                                    </td>
                                    <td align="left">
                                        <?php if ($isPaymentProofView) {
                                            echo text(getListItemTitle('payment_ins', (string)$Ins));
                                        } else { ?>
                                            <input id="HiddenIns<?php echo attr($CountIndex); ?>" name="HiddenIns<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($Ins); ?>" /><?php echo generate_select_list("payment_ins$CountIndex", "payment_ins", "$Ins", "Insurance/Patient", '', 'w-100', 'ActionOnInsPat("' . $CountIndex . '")'); ?>
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <?php echo text($ServiceDate); ?>
                                    </td>
                                    <td align="right">
                                        <?php if (!$isPaymentProofView) { ?><input name="HiddenEncounter<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($Encounter); ?>" /><?php } ?><?php echo text($Encounter); ?>
                                    </td>
                                    <td>
                                        <?php if (!$isPaymentProofView) { ?>
                                            <input name="HiddenCodetype<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($Codetype); ?>" />
                                            <input name="HiddenCode<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($Code); ?>" />
                                        <?php } ?>
                                        <?php echo text($Codetype . "-" . $Code . $ModifierString); ?>
                                        <?php if (!$isPaymentProofView) { ?><input name="HiddenModifier<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($Modifier); ?>" /><?php } ?>
                                    </td>
                                    <?php if ($isPaymentProofView) { ?>
                                        <td class="text-nowrap">
                                            <?php if ($claimDenialInfo !== null) { ?>
                                                <?php echo text('V' . $claimDenialInfo['version'] . ' - ' . implode(', ', array_values($claimDenialInfo['codes']))); ?>
                                            <?php } else { ?>
                                                <span class="text-muted"><?php echo xlt('Not available'); ?></span>
                                            <?php } ?>
                                        </td>
                                    <?php } ?>
                                    <td align="right">
                                        <?php if (!$isPaymentProofView) { ?><input id="HiddenChargeAmount<?php echo attr($CountIndex); ?>" name="HiddenChargeAmount<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($Fee); ?>" /><?php } ?><?php echo text($Fee); ?>
                                    </td>
                                    <td align="right">
                                        <?php if (!$isPaymentProofView) { ?><input id="HiddenCopayAmount<?php echo attr($CountIndex); ?>" name="HiddenCopayAmount<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($Copay); ?>"><?php } ?><?php echo text(number_format($Copay, 2)); ?>
                                    </td>
                                    <td align="right" id="RemainderTd<?php echo attr($CountIndex); ?>"> <?php echo text(round($Remainder, 2)); ?> </td>
                                    <?php if (!$isPaymentProofView) { ?><input name="HiddenRemainderTd<?php echo attr($CountIndex); ?>" id="HiddenRemainderTd<?php echo attr($CountIndex); ?>" value="<?php echo attr(round($Remainder, 2)); ?>" type="hidden" /><?php } ?>
                                    <td>
                                        <?php if ($isPaymentProofView) {
                                            echo text(number_format((float)$AllowedDB, 2));
                                        } else { ?>
                                            <input autocomplete="off" id="Allowed<?php echo attr($CountIndex); ?>" name="Allowed<?php echo attr($CountIndex); ?>" onchange="ValidateNumeric(this);ScreenAdjustment(this,<?php echo attr_js($CountIndex); ?>);UpdateTotalValues(1,<?php echo attr_js($TotalRows); ?>,'Allowed','allowtotal');UpdateTotalValues(1,<?php echo attr_js($TotalRows); ?>,'Payment','paymenttotal');UpdateTotalValues(1,<?php echo attr_js($TotalRows); ?>,'AdjAmount','AdjAmounttotal');RestoreValues(<?php echo attr_js($CountIndex); ?>)" onkeydown="PreventIt(event)"  class="text-right input-sm w-100" type="text" value="<?php echo attr($AllowedDB); ?>" />
                                        <?php } ?>
                                    </td>

                                    <td>
                                        <?php if ($isPaymentProofView) {
                                            echo text(number_format((float)$PaymentDB, 2));
                                        } else { ?>
                                            <input autocomplete="off" id="Payment<?php echo attr($CountIndex); ?>" name="Payment<?php echo attr($CountIndex); ?>" onchange="ValidateNumeric(this);ScreenAdjustment(this,<?php echo attr_js($CountIndex); ?>);UpdateTotalValues(1,<?php echo attr_js($TotalRows); ?>,'Payment','paymenttotal');RestoreValues(<?php echo attr_js($CountIndex); ?>)" onkeydown="PreventIt(event)"  class="text-right  input-sm w-100" type="text" value="<?php echo attr($PaymentDB); ?>" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <?php if ($isPaymentProofView) {
                                            echo text(number_format((float)$AdjAmountDB, 2));
                                        } else { ?>
                                            <input autocomplete="off" id="AdjAmount<?php echo attr($CountIndex); ?>" name="AdjAmount<?php echo attr($CountIndex); ?>" onchange="ValidateNumeric(this);ScreenAdjustment(this,<?php echo attr_js($CountIndex); ?>);UpdateTotalValues(1,<?php echo attr_js($TotalRows); ?>,'AdjAmount','AdjAmounttotal');RestoreValues(<?php echo attr_js($CountIndex); ?>)" onkeydown="PreventIt(event)"  class="text-right  input-sm w-100" type="text" value="<?php echo attr($AdjAmountDB); ?>" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <?php if ($isPaymentProofView) {
                                            echo text(number_format((float)$DeductibleDB, 2));
                                        } else { ?>
                                            <input autocomplete="off" id="Deductible<?php echo attr($CountIndex); ?>" name="Deductible<?php echo attr($CountIndex); ?>" onchange="ValidateNumeric(this);UpdateTotalValues(1,<?php echo attr_js($TotalRows); ?>,'Deductible','deductibletotal');" onkeydown="PreventIt(event)"  class="text-right  input-sm w-100" type="text" value="<?php echo attr($DeductibleDB); ?>" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <?php if ($isPaymentProofView) {
                                            echo text(number_format((float)$TakebackDB, 2));
                                        } else { ?>
                                            <input autocomplete="off" id="Takeback<?php echo attr($CountIndex); ?>" name="Takeback<?php echo attr($CountIndex); ?>" onchange="ValidateNumeric(this);ScreenAdjustment(this,<?php echo attr_js($CountIndex); ?>);UpdateTotalValues(1,<?php echo attr_js($TotalRows); ?>,'Takeback','takebacktotal');RestoreValues(<?php echo attr_js($CountIndex); ?>)" onkeydown="PreventIt(event)"  class="text-right  input-sm w-100" type="text" value="<?php echo attr($TakebackDB); ?>" />
                                        <?php } ?>
                                    </td>
                                    <td align="left">
                                        <?php if ($isPaymentProofView) {
                                            echo text(getListItemTitle('msp_remit_codes', $ReasonCodeDB));
                                        } else { ?>
                                            <input id="HiddenReasonCode<?php echo attr($CountIndex); ?>" name="HiddenReasonCode<?php echo attr($CountIndex); ?>" type="hidden" value="<?php echo attr($ReasonCodeDB); ?>" /><?php echo generate_select_list("ReasonCode$CountIndex", "msp_remit_codes", "$ReasonCodeDB", "MSP", '', 'w-100'); ?>
                                        <?php } ?>
                                    </td>
                                    <td align="center">
                                        <?php if ($isPaymentProofView) {
                                            echo text($FollowUpDB === 'y' ? xlt('Yes') : '');
                                        } else { ?>
                                            <input id="FollowUp<?php echo attr($CountIndex); ?>" name="FollowUp<?php echo attr($CountIndex); ?>" onclick="ActionFollowUp(<?php echo attr_js($CountIndex); ?>)" type="checkbox" value="y" />
                                        <?php } ?>
                                    </td>
                                    <td>
                                        <?php if ($isPaymentProofView) {
                                            echo text($FollowUpReasonDB);
                                        } else { ?>
                                            <input id="FollowUpReason<?php echo attr($CountIndex); ?>" name="FollowUpReason<?php echo attr($CountIndex); ?>" onkeydown="PreventIt(event)" class=" input-sm w-100" type="text" value="<?php echo attr($FollowUpReasonDB); ?>" readonly>
                                        <?php } ?>
                                    </td>
                                    </tr><?php
                                }//End of while ($RowSearch = sqlFetchArray($ResultSearch))
                                ?>
                                <?php
                            }//End of if(sqlNumRows($ResultSearch)>0)
                        } while ($RowSearchSub = sqlFetchArray($ResultSearchSub));
                        if ($Table === 'yes') { ?>
                            <tr>
                                <td class="text-right text-dark" align="left" colspan="<?php echo attr($isPaymentProofView ? 10 : 9); ?>"><b><?php echo (xlt("Totals") . ": ") ?></b></td>
                                <td class="bg-dark text-light" align="center" id="allowtotal"><?php echo text(number_format($allowedtot, 2)); ?></td>
                                <td class="bg-dark text-light" align="center" id="paymenttotal"><?php echo text(number_format($paymenttot, 2)); ?></td>
                                <td class="bg-dark text-light" align="center" id="AdjAmounttotal"><?php echo text(number_format($adjamttot, 2)); ?></td>
                                <td class="bg-dark text-light" align="center" id="deductibletotal"><?php echo text(number_format($deductibletot, 2)); ?></td>
                                <td class="bg-dark text-light" align="center" id="takebacktotal"><?php echo text(number_format($takebacktot, 2)); ?></td>
                                <td align="center" colspan="2">&nbsp;</td>
                                <td align="right">
                                    <?php if (!$isPaymentProofView) { ?>
                                        <button type="button" class="btn btn-sm btn-secondary btn-refresh pull-right"
                                            onclick="updateAllFormTotals(<?php echo attr_js($TotalRows); ?>);"><?php echo xlt("Recalculate"); ?></button>
                                    <?php } ?>
                                </td>
                            </tr>
                            </table>
                            <?php
                        }
                        ?>
                        <?php
                        echo '<br/>';
                    }//End of if($RowSearchSub = sqlFetchArray($ResultSearchSub))
                    ?>
                    <?php if ($Table === 'yes') { ?>
                    </div>
                    </div>
                    <?php } ?>
                    <?php if (!$isPaymentProofView) { ?>
                    <div>
                        <?php
                        require_once("payment_pat_sel.inc.php"); //Patient ajax section and listing of charges.
                        ?>
                    </div>
                    <?php } ?>
                    <?php
                }//End of if($payment_id*1>0)
                ?>
                <?php //can change position of buttons by creating a class 'position-override' and adding rule text-align:center or right as the case may be in individual stylesheets ?>
                <?php if (!$isPaymentProofView) { ?>
                    <div class="form-group clearfix">
                        <div class="col-sm-12 text-left position-override">
                            <div class="btn-group" role="group">
                                <a class="btn btn-secondary btn-save" href="#" onclick="return ModifyPayments();"><span><?php echo xlt('Modify Payments'); ?></span></a>
                                <a class="btn btn-secondary btn-save" href="#" onclick="return FinishPayments();"><span><?php echo xlt('Finish Payments'); ?></span></a>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <input type="hidden" name="hidden_patient_code" id="hidden_patient_code" value="<?php echo attr($hidden_patient_code ?? ''); ?>" />
                        <input type='hidden' name='mode' id='mode' value='' />
                        <input type='hidden' name='ajax_mode' id='ajax_mode' value='' />
                        <input type="hidden" name="after_value" id="after_value" value="<?php echo attr($_POST["mode"] ?? ''); ?>" />
                        <input type="hidden" name="payment_id" id="payment_id" value="<?php echo attr($payment_id); ?>" />
                        <input type="hidden" name="hidden_type_code" id="hidden_type_code" value="<?php echo attr($TypeCode); ?>" />
                        <input type='hidden' name='global_amount' id='global_amount' value='' />
                        <input type='hidden' name='DeletePaymentDistributionId' id='DeletePaymentDistributionId' value='' />
                        <input type="hidden" name="ActionStatus" id="ActionStatus" value="<?php echo attr($Message ?? ''); ?>" />
                        <input type='hidden' name='CountIndexAbove' id='CountIndexAbove' value='<?php echo (int) attr($CountIndexAbove); ?>' />
                        <input type='hidden' name='CountIndexBelow' id='CountIndexBelow' value='<?php echo (int) attr($CountIndexBelow); ?>' />
                        <input type="hidden" name="ParentPage" id="ParentPage" value="<?php echo attr($_REQUEST['ParentPage'] ?? ''); ?>" />
                    </div>
                </form>
                <?php } ?>
    </div><!-- End of container div-->
    <script>
        function ResetForm() {//Resets form used in the 'Cancel Changes' button in the master screen.
            document.forms[0].reset();
            document.getElementById('TdUnappliedAmount').innerHTML = '0.00';
            document.getElementById('div_insurance_or_patient').innerHTML = '&nbsp;';
            CheckVisible('yes');//Payment Method is made 'Check Payment' and the Check box is made visible.
            PayingEntityAction();//Paying Entity is made 'insurance' and Payment Category is 'Insurance Payment'
        }

        <?php if (!$isPaymentProofView) { ?>
            $(function () {
                if (document.getElementById("TableDistributePortion")) {
                    $("html").animate({scrollTop: $("#TableDistributePortion").offset().top}, 800);
                } else if (document.getElementById("TableDistributedEdit")) {
                    $("html").animate({scrollTop: $("#TableDistributedEdit").offset().top}, 800);
                }
            });
        <?php } ?>
    </script>
</body>
</html>
