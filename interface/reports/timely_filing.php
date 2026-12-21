<?php

declare(strict_types=1);

require_once("../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use Symfony\Component\HttpFoundation\Request;

if (!AclMain::aclCheckCore('acct', 'rep') && !AclMain::aclCheckCore('acct', 'rep_a')) {
    AccessDeniedHelper::denyWithTemplate(
        'ACL check failed for timely filing policy maintenance',
        xl('Timely Filing')
    );
}

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$request = Request::createFromGlobals();
$isPost = $request->isMethod('POST');
$errors = [];
$selectedInsuranceCompanyId = $request->query->getInt('insurance_company_id', 0);
$filingLimit = '';
$notes = '';

$insuranceCompanies = [];
$companyResult = sqlStatement(
    "SELECT DISTINCT id, TRIM(name) AS name
       FROM insurance_companies
      WHERE name IS NOT NULL
        AND TRIM(name) <> ''
      ORDER BY name, id"
);
while ($company = sqlFetchArray($companyResult)) {
    $insuranceCompanies[] = [
        'id' => (int)$company['id'],
        'name' => (string)$company['name'],
    ];
}

if ($isPost) {
    $postData = $request->request->all();
    $csrfToken = $postData['csrf_token_form'] ?? '';
    if (!is_string($csrfToken) || !CsrfUtils::verifyCsrfToken($csrfToken, session: $session)) {
        CsrfUtils::csrfNotVerified();
    }

    $postedInsuranceCompanyId = filter_var(
        $postData['insurance_company_id'] ?? null,
        FILTER_VALIDATE_INT
    );
    $selectedInsuranceCompanyId = is_int($postedInsuranceCompanyId) && $postedInsuranceCompanyId > 0
        ? $postedInsuranceCompanyId
        : 0;
    $postedLimit = $postData['filing_limit'] ?? '';
    $postedNotes = $postData['notes'] ?? '';
    $filingLimit = is_string($postedLimit) ? trim($postedLimit) : '';
    $notes = is_string($postedNotes) ? trim($postedNotes) : '';

    $selectedCompany = $selectedInsuranceCompanyId > 0
        ? sqlQuery(
            "SELECT id
               FROM insurance_companies
              WHERE id = ?
                AND name IS NOT NULL
                AND TRIM(name) <> ''
              LIMIT 1",
            [$selectedInsuranceCompanyId]
        )
        : false;

    if (!$selectedCompany) {
        $errors[] = xlt('Choose a valid insurance company.');
    }
    if ($filingLimit === '') {
        $errors[] = xlt('Enter a timely filing limit.');
    } elseif (mb_strlen($filingLimit, 'UTF-8') > 100) {
        $errors[] = xlt('The timely filing limit must be 100 characters or fewer.');
    }

    if ($errors === []) {
        sqlStatement(
            "INSERT INTO insurance_timely_filing (insurance_company_id, filing_limit, notes)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE
                 filing_limit = VALUES(filing_limit),
                 notes = VALUES(notes)",
            [$selectedInsuranceCompanyId, $filingLimit, $notes !== '' ? $notes : null]
        );

        header('Location: timely_filing.php?' . http_build_query([
            'insurance_company_id' => $selectedInsuranceCompanyId,
            'saved' => 1,
        ]));
        exit;
    }
} elseif ($selectedInsuranceCompanyId > 0) {
    $selectedCompany = sqlQuery(
        "SELECT id
           FROM insurance_companies
          WHERE id = ?
            AND name IS NOT NULL
            AND TRIM(name) <> ''
          LIMIT 1",
        [$selectedInsuranceCompanyId]
    );
    if (!$selectedCompany) {
        $errors[] = xlt('Choose a valid insurance company.');
        $selectedInsuranceCompanyId = 0;
    } else {
        $policy = sqlQuery(
            "SELECT filing_limit, notes
               FROM insurance_timely_filing
              WHERE insurance_company_id = ?",
            [$selectedInsuranceCompanyId]
        );
        if ($policy) {
            $filingLimit = (string)$policy['filing_limit'];
            $notes = (string)($policy['notes'] ?? '');
        }
    }
}

$policyResult = sqlStatement(
    "SELECT t.insurance_company_id, t.filing_limit, t.notes, t.last_updated, ic.name
       FROM insurance_timely_filing AS t
       JOIN insurance_companies AS ic ON ic.id = t.insurance_company_id
      ORDER BY ic.name, ic.id"
);
$policies = [];
while ($policy = sqlFetchArray($policyResult)) {
    $policies[] = $policy;
}

?>
<!DOCTYPE html>
<html>
<head>
    <title><?php echo xlt('Timely Filing'); ?></title>
    <?php Header::setupHeader(); ?>
</head>
<body>
<div class="container-fluid">
    <h1><?php echo xlt('Timely Filing Policies'); ?></h1>
    <p class="text-muted">
        <?php echo xlt('Enter the filing limit confirmed for the payer. The general ranges in the reference PDF can vary by policy and state.'); ?>
    </p>

    <?php if ($request->query->get('saved') === '1') { ?>
        <div class="alert alert-success" role="status"><?php echo xlt('Timely filing policy saved.'); ?></div>
    <?php } ?>
    <?php if ($errors !== []) { ?>
        <div class="alert alert-danger" role="alert">
            <ul class="mb-0">
                <?php foreach ($errors as $error) { ?>
                    <li><?php echo text($error); ?></li>
                <?php } ?>
            </ul>
        </div>
    <?php } ?>

    <section class="card mb-4">
        <div class="card-body">
            <h2 class="h4"><?php echo xlt('Add or update a policy'); ?></h2>
            <form method="get" action="timely_filing.php" class="form-row align-items-end mb-3">
                <div class="form-group col-md-8">
                    <label for="insurance_company_id"><?php echo xlt('Insurance company'); ?></label>
                    <select class="form-control" id="insurance_company_id" name="insurance_company_id" onchange="this.form.submit()">
                        <option value=""><?php echo xlt('Select an insurance company'); ?></option>
                        <?php foreach ($insuranceCompanies as $company) { ?>
                            <option value="<?php echo attr((string)$company['id']); ?>"
                                <?php echo $selectedInsuranceCompanyId === $company['id'] ? 'selected' : ''; ?>>
                                <?php echo text($company['name']); ?>
                            </option>
                        <?php } ?>
                    </select>
                </div>
                <div class="form-group col-md-4">
                    <button class="btn btn-secondary" type="submit"><?php echo xlt('Load policy'); ?></button>
                </div>
            </form>

            <form method="post" action="timely_filing.php">
                <input type="hidden" name="csrf_token_form" value="<?php echo attr(CsrfUtils::collectCsrfToken($session)); ?>">
                <input type="hidden" name="insurance_company_id" value="<?php echo attr((string)$selectedInsuranceCompanyId); ?>">
                <div class="form-group">
                    <label for="filing_limit"><?php echo xlt('Timely filing limit'); ?></label>
                    <input class="form-control" type="text" id="filing_limit" name="filing_limit"
                        maxlength="100" value="<?php echo attr($filingLimit); ?>"
                        placeholder="<?php echo attr(xl('For example: 90 days or 90-180 days')); ?>" required>
                </div>
                <div class="form-group">
                    <label for="notes"><?php echo xlt('Notes'); ?></label>
                    <textarea class="form-control" id="notes" name="notes" rows="3"><?php echo text($notes); ?></textarea>
                </div>
                <button class="btn btn-primary" type="submit" <?php echo $selectedInsuranceCompanyId > 0 ? '' : 'disabled'; ?>>
                    <?php echo xlt('Save policy'); ?>
                </button>
            </form>
        </div>
    </section>

    <section class="card">
        <div class="card-body">
            <h2 class="h4"><?php echo xlt('Saved policies'); ?></h2>
            <?php if ($policies === []) { ?>
                <p class="text-muted mb-0"><?php echo xlt('No timely filing policies have been entered.'); ?></p>
            <?php } else { ?>
                <div class="table-responsive">
                    <table class="table table-sm table-striped">
                        <thead>
                        <tr>
                            <th><?php echo xlt('Insurance company'); ?></th>
                            <th><?php echo xlt('Timely filing limit'); ?></th>
                            <th><?php echo xlt('Notes'); ?></th>
                            <th><?php echo xlt('Last updated'); ?></th>
                            <th><?php echo xlt('Action'); ?></th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($policies as $savedPolicy) { ?>
                            <tr>
                                <td><?php echo text($savedPolicy['name']); ?></td>
                                <td><?php echo text($savedPolicy['filing_limit']); ?></td>
                                <td><?php echo text($savedPolicy['notes'] ?? ''); ?></td>
                                <td><?php echo text($savedPolicy['last_updated']); ?></td>
                                <td>
                                    <a class="btn btn-sm btn-outline-primary"
                                        href="timely_filing.php?<?php echo attr(http_build_query([
                                            'insurance_company_id' => (int)$savedPolicy['insurance_company_id'],
                                        ])); ?>">
                                        <?php echo xlt('Edit'); ?>
                                    </a>
                                </td>
                            </tr>
                        <?php } ?>
                        </tbody>
                    </table>
                </div>
            <?php } ?>
        </div>
    </section>
</div>
</body>
</html>
