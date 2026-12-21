<?php

/*
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class DenialResolutionHint
{
    public static function reasonsForCode(string $code): array
    {
        if (self::isCo18($code)) {
            return ['Duplicate', 'ReSubmission'];
        }

        return self::standardReasonsForCode($code);
    }

    public static function actionsForCode(string $code): array
    {
        if (self::isCo18($code)) {
            return ['Appeal', 'Writeoff'];
        }

        $reasonCode = self::reasonCode($code);
        $isCoDenial = preg_match('/(?:^|[^A-Z0-9])CO(?:[-_ ]?\d{1,3})?(?:$|[^A-Z0-9])/i', trim($code)) === 1;
        if ($isCoDenial && in_array($reasonCode, ['16', '22', '27', '29'], true)) {
            return ['Appeal', 'Writeoff'];
        }

        return [];
    }

    public static function resolutionForRow(
        string $code,
        bool $isSameEncounterResubmission,
        bool $insurancePaid,
        bool $writeoffDone
    ): array {
        if (self::isCo18($code)) {
            return [
                'status' => $writeoffDone ? 'Closed' : 'Open',
                'reason' => $isSameEncounterResubmission ? 'ReSubmission' : 'Duplicate',
                'action' => $writeoffDone
                    ? 'Appeal'
                    : ($insurancePaid ? 'Writeoff' : 'Appeal'),
            ];
        }

        $statuses = self::statusesForCode($code);
        $reasons = self::reasonsForCode($code);
        $actions = self::actionsForCode($code);
        $action = self::isCo29($code)
            ? ($writeoffDone ? 'Writeoff' : 'Appeal')
            : ($actions[0] ?? '');

        return [
            'status' => $writeoffDone && in_array('Closed', $statuses, true) ? 'Closed' : ($statuses[0] ?? ''),
            'reason' => $reasons[0] ?? '',
            'action' => $action,
        ];
    }

    public static function sameEncounterResubmissionHint(string $code, bool $isSameEncounterResubmission): string
    {
        if ($isSameEncounterResubmission && self::isCo18($code)) {
            return 'Exact same encounter resubmission: verify the prior claim payer status (276/277) before taking action; do not submit again until its status is confirmed.';
        }

        return '';
    }

    private static function standardReasonsForCode(string $code): array
    {
        $reasonCode = self::reasonCode($code);
        if ($reasonCode === '') {
            return [];
        }

        return match ($reasonCode) {
            '16' => [
                'Review CARC/RARC Codes',
                'Correct Provider NPI',
                'Correct Patient Identifier',
            ],
            '18' => [
                'Verify Original Claim',
                'Review Duplicate Submission',
                'Contact Payer',
                'Submit Reconsideration',
                'Correct and Resubmit Claim',
            ],
            '22' => [
                'Verify COB Information',
            ],
            '27' => [
                'Verified Eligibility on DOS',
                'Coverage Terminated',
            ],
            '29' => [
                'Filing Limit Expired',
                'Submit Timely Filing Appeal',
            ],
            default => [],
        };
    }

    public static function statusesForCode(string $code): array
    {
        $normalizedCode = strtoupper(trim($code));
        if (self::isCo18($normalizedCode)) {
            return ['Open', 'Closed'];
        }

        $reasonCode = self::reasonCode($normalizedCode);

        return match ($reasonCode) {
            '16' => [
                'Open',
                'Under Review',
                'Correction Required',
                'Corrected',
                'Resubmitted',
                'Payment Received',
                'Resolved',
            ],
            '22' => [
                'Open',
                'Under Review',
                'Pending Information',
                'Correction Required',
                'Resubmitted',
                'Payment Received',
                'Resolved',
            ],
            '27' => [
                'Open',
                'Under Review',
                'Pending Information',
                'Correction Required',
                'Resubmitted',
                'Resolved',
            ],
            '29' => [
                'Open',
                'Under Review',
                'Appeal Submitted',
                'Appeal Pending',
                'Adjusted/Write-Off',
                'Closed',
            ],
            default => preg_match('/(?:^|[^A-Z0-9])CO(?:[-_ ]?\d{1,3})?(?:$|[^A-Z0-9])/', $normalizedCode)
                ? [
                    'Open',
                    'Under Review',
                    'Pending Payer Response',
                    'Reconsideration Submitted',
                    'Resolved',
                    'Closed',
                ]
                : [],
        };
    }

    public static function forRarc(string $rarc): string
    {
        return match (strtoupper(trim($rarc))) {
            'M76' => 'Verify the claim has a complete, valid diagnosis supported by the documentation and linked to the service; correct the claim and resubmit it.',
            'M51' => 'Verify the submitted procedure code against the medical record and payer requirements; correct it only if documentation supports the change, then submit a corrected claim.',
            'N286' => 'Verify the referring provider\'s primary identifier against provider records and payer requirements; correct it only if documentation supports the change, then submit a corrected claim.',
            'N382' => 'Valid N382 scenario: the claim was submitted with a missing, mistyped, incomplete, or payer-mismatched patient/member identifier. Confirm the identifier on the insurance card and the payer eligibility response for the date of service; if the 835 confirms N382, correct the claim identifier and submit a corrected claim or appeal as the payer directs. Do not change the patient chart identifier without supporting documentation.',
            default => '',
        };
    }

    public static function statusFilterOptions(): array
    {
        return ['Open', 'Closed', 'Manual'];
    }

    public static function statusMatchesFilter(string $status, string $filter): bool
    {
        $status = trim($status);
        $filter = trim($filter);
        if ($status === '' || !in_array($filter, self::statusFilterOptions(), true)) {
            return false;
        }

        if ($filter === 'Manual') {
            return strcasecmp($status, 'Manual') === 0;
        }
        if (strcasecmp($status, 'Manual') === 0) {
            return false;
        }

        $closedStatuses = ['Closed', 'Resolved', 'Payment Received', 'Adjusted/Write-Off'];
        $isClosed = false;
        foreach ($closedStatuses as $closedStatus) {
            if (strcasecmp($status, $closedStatus) === 0) {
                $isClosed = true;
                break;
            }
        }

        return $filter === 'Closed' ? $isClosed : !$isClosed;
    }

    private static function reasonCode(string $code): string
    {
        if (preg_match('/(?:^|[^A-Z0-9])(?:CO|PR)[-_ ]?(\d{1,3})(?:$|[^A-Z0-9])/', strtoupper(trim($code)), $matches)) {
            return $matches[1];
        }

        return preg_match('/^\d{1,3}$/', trim($code)) ? trim($code) : '';
    }

    private static function isCo18(string $code): bool
    {
        return preg_match('/^(?:CO[-_ ]?)?18$/i', trim($code)) === 1;
    }

    private static function isCo29(string $code): bool
    {
        return preg_match('/^(?:CO[-_ ]?)?29$/i', trim($code)) === 1;
    }
}
