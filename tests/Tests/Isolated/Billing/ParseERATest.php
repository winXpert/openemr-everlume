<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing;

use OpenEMR\Billing\DenialResolutionHint;
use OpenEMR\Billing\EraRemarkResolver;
use OpenEMR\Billing\ParseERA;
use PHPUnit\Framework\TestCase;

/**
 * Tests for ParseERA float type correctness.
 *
 * These tests specifically cover the fix where chg/paid values were stored as
 * strings ('0') rather than floats (0.0), which caused the strict === 0.0
 * comparison in sl_eob_process.php to be permanently dead code.
 */
class ParseERATest extends TestCase
{
    public function testDenialReasonsAreProvidedForSupportedDenialCodes(): void
    {
        $this->assertSame(
            ['Review CARC/RARC Codes', 'Correct Provider NPI', 'Correct Patient Identifier'],
            DenialResolutionHint::reasonsForCode('CO-16')
        );
        $this->assertSame(
            ['Duplicate', 'ReSubmission'],
            DenialResolutionHint::reasonsForCode('CO-18')
        );
        $this->assertSame(
            ['Verify COB Information'],
            DenialResolutionHint::reasonsForCode('PR-22')
        );
        $this->assertSame(
            ['Filing Limit Expired', 'Submit Timely Filing Appeal'],
            DenialResolutionHint::reasonsForCode('CO-29')
        );
        $this->assertSame(
            ['Verified Eligibility on DOS', 'Coverage Terminated'],
            DenialResolutionHint::reasonsForCode('CO-27')
        );
        $this->assertSame([], DenialResolutionHint::reasonsForCode('CO-45'));
    }

    public function testResolutionActionsAreAvailableForSupportedDenialCodes(): void
    {
        $this->assertSame(['Appeal', 'Writeoff'], DenialResolutionHint::actionsForCode('CO-18'));
        foreach (['CO-16', 'CO-22 / PR-22', 'CO-27', 'CO-29'] as $code) {
            $this->assertSame(['Appeal', 'Writeoff'], DenialResolutionHint::actionsForCode($code));
        }
        $this->assertSame([], DenialResolutionHint::actionsForCode('CO-45'));
    }

    public function testCo29ResolutionActionFollowsWriteoffState(): void
    {
        $this->assertSame(
            ['status' => 'Open', 'reason' => 'Filing Limit Expired', 'action' => 'Appeal'],
            DenialResolutionHint::resolutionForRow('CO-29', false, false, false)
        );
        $this->assertSame(
            ['status' => 'Closed', 'reason' => 'Filing Limit Expired', 'action' => 'Writeoff'],
            DenialResolutionHint::resolutionForRow('CO-29', false, false, true)
        );
    }

    public function testCo27DefaultReasonIsVerifiedEligibilityOnDos(): void
    {
        $this->assertSame(
            [
                'status' => 'Open',
                'reason' => 'Verified Eligibility on DOS',
                'action' => 'Appeal',
            ],
            DenialResolutionHint::resolutionForRow('CO-27', false, false, false)
        );
    }

    public function testCo18ResolutionValuesFollowClaimState(): void
    {
        $this->assertSame(
            ['status' => 'Closed', 'reason' => 'Duplicate', 'action' => 'Appeal'],
            DenialResolutionHint::resolutionForRow('CO-18', false, true, true)
        );
        $this->assertSame(
            ['status' => 'Open', 'reason' => 'Duplicate', 'action' => 'Writeoff'],
            DenialResolutionHint::resolutionForRow('CO-18', false, true, false)
        );
        $this->assertSame(
            ['status' => 'Closed', 'reason' => 'ReSubmission', 'action' => 'Appeal'],
            DenialResolutionHint::resolutionForRow('CO-18', true, true, true)
        );
        $this->assertSame(
            ['status' => 'Open', 'reason' => 'ReSubmission', 'action' => 'Writeoff'],
            DenialResolutionHint::resolutionForRow('CO-18', true, true, false)
        );
        $this->assertSame(
            ['status' => 'Open', 'reason' => 'ReSubmission', 'action' => 'Appeal'],
            DenialResolutionHint::resolutionForRow('CO-18', true, false, false)
        );
        $this->assertSame(
            ['status' => 'Open', 'reason' => 'Duplicate', 'action' => 'Appeal'],
            DenialResolutionHint::resolutionForRow('18', false, false, false)
        );
    }

    public function testSameEncounterResubmissionGetsSpecificHintOnlyForCo18(): void
    {
        $this->assertSame(
            'Exact same encounter resubmission: verify the prior claim payer status (276/277) before taking action; do not submit again until its status is confirmed.',
            DenialResolutionHint::sameEncounterResubmissionHint('CO-18', true)
        );
        $this->assertSame('', DenialResolutionHint::sameEncounterResubmissionHint('CO-18', false));
        $this->assertSame('', DenialResolutionHint::sameEncounterResubmissionHint('CO-29', true));
    }

    public function testN382RarcSuggestsVerifyingThePatientIdentifier(): void
    {
        $this->assertSame(
            'Valid N382 scenario: the claim was submitted with a missing, mistyped, incomplete, or payer-mismatched patient/member identifier. Confirm the identifier on the insurance card and the payer eligibility response for the date of service; if the 835 confirms N382, correct the claim identifier and submit a corrected claim or appeal as the payer directs. Do not change the patient chart identifier without supporting documentation.',
            DenialResolutionHint::forRarc('n382')
        );
    }

    public function testDenialStatusesUseSpecificListsOrGenericCoStatuses(): void
    {
        $this->assertSame(
            [
                'Open',
                'Under Review',
                'Appeal Submitted',
                'Appeal Pending',
                'Adjusted/Write-Off',
                'Closed',
            ],
            DenialResolutionHint::statusesForCode('CO-29')
        );
        $this->assertSame(
            ['Open', 'Closed'],
            DenialResolutionHint::statusesForCode('CO-18')
        );
        $this->assertSame(
            [
                'Open',
                'Under Review',
                'Pending Information',
                'Correction Required',
                'Resubmitted',
                'Payment Received',
                'Resolved',
            ],
            DenialResolutionHint::statusesForCode('CO-22 / PR-22')
        );
        $this->assertSame(
            [
                'Open',
                'Under Review',
                'Pending Information',
                'Correction Required',
                'Resubmitted',
                'Resolved',
            ],
            DenialResolutionHint::statusesForCode('CO-27')
        );
        $this->assertSame(
            [
                'Open',
                'Under Review',
                'Correction Required',
                'Corrected',
                'Resubmitted',
                'Payment Received',
                'Resolved',
            ],
            DenialResolutionHint::statusesForCode('CO-16')
        );
        $this->assertSame([], DenialResolutionHint::statusesForCode('PR-45'));
    }

    public function testDenialStatusFilterMapsExistingStatusesToOpenClosedAndManual(): void
    {
        $this->assertSame(['Open', 'Closed', 'Manual'], DenialResolutionHint::statusFilterOptions());
        $this->assertTrue(DenialResolutionHint::statusMatchesFilter('Open', 'Open'));
        $this->assertTrue(DenialResolutionHint::statusMatchesFilter('Under Review', 'Open'));
        $this->assertFalse(DenialResolutionHint::statusMatchesFilter('Resolved', 'Open'));
        $this->assertTrue(DenialResolutionHint::statusMatchesFilter('Payment Received', 'Closed'));
        $this->assertTrue(DenialResolutionHint::statusMatchesFilter('Adjusted/Write-Off', 'Closed'));
        $this->assertTrue(DenialResolutionHint::statusMatchesFilter('Closed', 'Closed'));
        $this->assertTrue(DenialResolutionHint::statusMatchesFilter('Manual', 'Manual'));
        $this->assertFalse(DenialResolutionHint::statusMatchesFilter('Manual', 'Open'));
        $this->assertFalse(DenialResolutionHint::statusMatchesFilter('Open', 'Manual'));
        $this->assertFalse(DenialResolutionHint::statusMatchesFilter('Open', 'Unknown'));
    }

    // -------------------------------------------------------------------------
    // Fixtures
    // -------------------------------------------------------------------------

    /**
     * Minimal 835 with zero paid and a non-contractual adjustment (OA*96).
     */
    private function getZeroPaidNonContractualFixture(): string
    {
        return implode("\n", [
            'ISA*00*          *00*          *ZZ*PAYER          *ZZ*RECEIVER       *260101*1200*^*00501*000000001*0*P*:~',
            'GS*HP*PAYER*RECEIVER*20260101*1200*1*X*005010X221A1~',
            'ST*835*0001~',
            'BPR*I*0*C*NON************20260101~',
            'TRN*1*12345*1234567890~',
            'DTM*405*20260101~',
            'N1*PR*TEST PAYER~',
            'N1*PE*TEST PROVIDER*XX*1234567890~',
            'LX*1~',
            'CLP*CLAIM001*1*100.00*0*0*MC*12345~',
            'NM1*QC*1*DOE*JOHN****MI*123456789~',
            'SVC*HC:99213*100.00*0~',
            'DTM*472*20260101~',
            'CAS*OA*96*100.00~',
            'SE*15*0001~',
            'GE*1*1~',
            'IEA*1*000000001~',
        ]);
    }

    /**
     * Minimal 835 with zero paid and a contractual writeoff (CO*45).
     */
    private function getZeroPaidContractualWriteoffFixture(): string
    {
        return implode("\n", [
            'ISA*00*          *00*          *ZZ*PAYER          *ZZ*RECEIVER       *260101*1200*^*00501*000000001*0*P*:~',
            'GS*HP*PAYER*RECEIVER*20260101*1200*1*X*005010X221A1~',
            'ST*835*0001~',
            'BPR*I*0*C*NON************20260101~',
            'TRN*1*12345*1234567890~',
            'DTM*405*20260101~',
            'N1*PR*TEST PAYER~',
            'N1*PE*TEST PROVIDER*XX*1234567890~',
            'LX*1~',
            'CLP*CLAIM001*1*100.00*0*0*MC*12345~',
            'NM1*QC*1*DOE*JOHN****MI*123456789~',
            'SVC*HC:99213*100.00*0~',
            'DTM*472*20260101~',
            'CAS*CO*45*100.00~',
            'SE*15*0001~',
            'GE*1*1~',
            'IEA*1*000000001~',
        ]);
    }

    /**
     * Minimal 835 with a non-zero paid amount.
     */
    private function getNonZeroPaidFixture(): string
    {
        return implode("\n", [
            'ISA*00*          *00*          *ZZ*PAYER          *ZZ*RECEIVER       *260101*1200*^*00501*000000001*0*P*:~',
            'GS*HP*PAYER*RECEIVER*20260101*1200*1*X*005010X221A1~',
            'ST*835*0001~',
            'BPR*I*75.00*C*NON************20260101~',
            'TRN*1*12345*1234567890~',
            'DTM*405*20260101~',
            'N1*PR*TEST PAYER~',
            'N1*PE*TEST PROVIDER*XX*1234567890~',
            'LX*1~',
            'CLP*CLAIM001*1*100.00*75.00*0*MC*12345~',
            'NM1*QC*1*DOE*JOHN****MI*123456789~',
            'SVC*HC:99213*100.00*75.00~',
            'DTM*472*20260101~',
            'CAS*CO*45*25.00~',
            'SE*15*0001~',
            'GE*1*1~',
            'IEA*1*000000001~',
        ]);
    }

    /**
     * Minimal 835 whose 1000A payer loop is built from the given N1*PR segment
     * and an optional REF segment, for exercising payer identification.
     */
    private function getPayerLoopFixture(string $n1pr, ?string $ref = null): string
    {
        $segments = [
            'ISA*00*          *00*          *ZZ*PAYER          *ZZ*RECEIVER       *260101*1200*^*00501*000000001*0*P*:~',
            'GS*HP*PAYER*RECEIVER*20260101*1200*1*X*005010X221A1~',
            'ST*835*0001~',
            'BPR*I*75.00*C*NON************20260101~',
            'TRN*1*12345*1234567890~',
            'DTM*405*20260101~',
            $n1pr,
        ];

        if ($ref !== null) {
            $segments[] = $ref;
        }

        return implode("\n", array_merge($segments, [
            'N1*PE*TEST PROVIDER*XX*1234567890~',
            'LX*1~',
            'CLP*CLAIM001*1*100.00*75.00*0*MC*12345~',
            'NM1*QC*1*DOE*JOHN****MI*123456789~',
            'SVC*HC:99213*100.00*75.00~',
            'DTM*472*20260101~',
            'CAS*CO*45*25.00~',
            sprintf('SE*%d*0001~', $ref === null ? 13 : 14),
            'GE*1*1~',
            'IEA*1*000000001~',
        ]));
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Write fixture to a temp file, parse it, clean up, return $out.
     *
     * @return array<int|string, mixed>
     */
    private function parseFixture(string $content): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'era_test_');
        file_put_contents($tmp, $content);

        /** @var array<int|string, mixed> $out */
        $out = [];
        $cb = function (array &$o) use (&$out): void {
            $out = $o;
        };

        ParseERA::parseERA($tmp, $cb);
        unlink($tmp);

        return $out;
    }

    /**
     * Extract first svc row from parsed output.
     *
     * @param array<int|string, mixed> $out
     * @return array<string, mixed>
     */
    private function firstSvc(array $out): array
    {
        /** @var array<int, mixed> $svcs */
        $svcs = $out['svc'];
        /** @var array<string, mixed> $svc */
        $svc = $svcs[0];
        return $svc;
    }

    /**
     * Extract first adj row from a svc row.
     *
     * @param array<string, mixed> $svc
     * @return array<string, mixed>
     */
    private function firstAdj(array $svc): array
    {
        /** @var array<int, mixed> $adjs */
        $adjs = $svc['adj'];
        /** @var array<string, mixed> $adj */
        $adj = $adjs[0];
        return $adj;
    }

    // -------------------------------------------------------------------------
    // Type tests — chg/paid are floats, not strings
    // -------------------------------------------------------------------------

    public function testPaidIsFloat(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getNonZeroPaidFixture()));
        $this->assertIsFloat($svc['paid'], 'paid should be float, not string');
    }

    public function testChgIsFloat(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getNonZeroPaidFixture()));
        $this->assertIsFloat($svc['chg'], 'chg should be float, not string');
    }

    public function testPaidValueParsedCorrectly(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getNonZeroPaidFixture()));
        $this->assertSame(75.0, $svc['paid']);
    }

    public function testChgValueParsedCorrectly(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getNonZeroPaidFixture()));
        $this->assertSame(100.0, $svc['chg']);
    }

    // -------------------------------------------------------------------------
    // The quiet bug fix: '0' string vs 0.0 float strict comparison
    // -------------------------------------------------------------------------

    /**
     * Core regression test.
     *
     * Old behavior: paid was stored as string '0', so ($svc['paid'] === 0.0)
     * was always false — error detection in sl_eob_process was dead code.
     *
     * New behavior: paid is float 0.0, so the comparison is live.
     */
    public function testZeroPaidIsFloatNotString(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getZeroPaidNonContractualFixture()));
        $this->assertIsFloat($svc['paid'], 'zero paid should be float 0.0, not string "0"');
        $this->assertSame(0.0, $svc['paid']);
    }

    // -------------------------------------------------------------------------
    // Contractual writeoff (CO*45) — paid 0.0 but should NOT be flagged
    // -------------------------------------------------------------------------

    public function testContractualWriteoffGroupCode(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getZeroPaidContractualWriteoffFixture()));
        $adj = $this->firstAdj($svc);

        $this->assertSame(0.0, $svc['paid']);
        $this->assertSame('CO', $adj['group_code']);
        $this->assertSame('45', $adj['reason_code']);
    }

    public function testContractualWriteoffAmountIsFloat(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getZeroPaidContractualWriteoffFixture()));
        $adj = $this->firstAdj($svc);

        $this->assertIsFloat($adj['amount']);
        $this->assertSame(100.0, $adj['amount']);
    }

    // -------------------------------------------------------------------------
    // Non-contractual adjustment (OA*96) — zero paid, should be detectable
    // -------------------------------------------------------------------------

    public function testNonContractualAdjGroupCode(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getZeroPaidNonContractualFixture()));
        $adj = $this->firstAdj($svc);

        $this->assertSame('OA', $adj['group_code']);
        $this->assertSame('96', $adj['reason_code']);
    }

    public function testNonContractualAdjAmountIsFloat(): void
    {
        $svc = $this->firstSvc($this->parseFixture($this->getZeroPaidNonContractualFixture()));
        $adj = $this->firstAdj($svc);

        $this->assertIsFloat($adj['amount']);
        $this->assertSame(100.0, $adj['amount']);
    }

    // -------------------------------------------------------------------------
    // Payer identification — REF*2U overrides N104
    // -------------------------------------------------------------------------

    /**
     * With no REF*2U present, payer_id comes from N104.
     */
    public function testPayerIdFallsBackToN104(): void
    {
        $out = $this->parseFixture($this->getPayerLoopFixture('N1*PR*TEST PAYER*XV*N104ID~'));
        $this->assertSame('N104ID', $out['payer_id']);
    }

    /**
     * REF*2U overwrites the N104 value, as the N1*PR handler documents.
     */
    public function testRef2uOverridesN104(): void
    {
        $out = $this->parseFixture(
            $this->getPayerLoopFixture('N1*PR*TEST PAYER*XV*N104ID~', 'REF*2U*REFPAYERID~')
        );
        $this->assertSame('REFPAYERID', $out['payer_id']);
    }

    /**
     * Regression test.
     *
     * The qualifier check was written as trim($seg[1] == '2U'), so trim()
     * received the boolean result of the comparison rather than the segment
     * value. A padded qualifier compares false under PHP 8 string semantics,
     * trim(false) is '', and the override silently never happened — leaving
     * whatever N104 carried as the payer id.
     */
    public function testPaddedRef2uQualifierStillOverridesN104(): void
    {
        $out = $this->parseFixture(
            $this->getPayerLoopFixture('N1*PR*TEST PAYER*XV*N104ID~', 'REF* 2U *REFPAYERID~')
        );
        $this->assertSame('REFPAYERID', $out['payer_id']);
    }

    /**
     * A REF carrying some other qualifier is ignored, leaving N104 in place.
     * REF*EV is deliberately not used here: it is claimed by an earlier branch
     * that rejects it inside a loop.
     */
    public function testNonPayerRefQualifierIsIgnored(): void
    {
        $out = $this->parseFixture(
            $this->getPayerLoopFixture('N1*PR*TEST PAYER*XV*N104ID~', 'REF*TJ*SOMEOTHERID~')
        );
        $this->assertSame('N104ID', $out['payer_id']);
    }

    public function testSyntheticCo16EraIncludesM76DiagnosisRemarkAndHint(): void
    {
        $fixturePath = dirname(__DIR__, 3) . '/Fixtures/ERA/co16_missing_diagnosis.835';
        $fixture = file_get_contents($fixturePath);
        $this->assertIsString($fixture);

        $era = $this->parseFixture($fixture);
        $service = $this->firstSvc($era);
        $adjustment = $this->firstAdj($service);

        $this->assertSame('DEMO-202290', $era['our_claim_id']);
        $this->assertSame('90853', $service['code']);
        $this->assertSame('U1', $service['mod']);
        $this->assertSame('CO', $adjustment['group_code']);
        $this->assertSame('16', $adjustment['reason_code']);
        $this->assertSame('M76', $service['remark']);
        $this->assertSame(
            'Verify the claim has a complete, valid diagnosis supported by the documentation and linked to the service; correct the claim and resubmit it.',
            DenialResolutionHint::forRarc($service['remark'])
        );
    }

    public function testM51ResolutionHintRequiresProcedureCodeVerification(): void
    {
        $this->assertSame(
            'Verify the submitted procedure code against the medical record and payer requirements; correct it only if documentation supports the change, then submit a corrected claim.',
            DenialResolutionHint::forRarc('M51')
        );
    }

    public function testN286ResolutionHintRequiresReferringProviderIdentifierVerification(): void
    {
        $this->assertSame(
            'Verify the referring provider\'s primary identifier against provider records and payer requirements; correct it only if documentation supports the change, then submit a corrected claim.',
            DenialResolutionHint::forRarc('N286')
        );
    }

    public function testEraRemarkResolverMatchesClaimAndService(): void
    {
        $fixturePath = dirname(__DIR__, 3) . '/Fixtures/ERA/co16_missing_diagnosis.835';

        $this->assertSame(
            'M76',
            EraRemarkResolver::findServiceRemarkCode($fixturePath, 'DEMO-202290', '90853', 'U1', 'CO-16')
        );
        $this->assertSame(
            '',
            EraRemarkResolver::findServiceRemarkCode($fixturePath, 'DEMO-202290', '90853', '', 'CO-16')
        );
        $this->assertSame(
            '',
            EraRemarkResolver::findServiceRemarkCode($fixturePath, 'OTHER-202290', '90853', 'U1', 'CO-16')
        );
        $this->assertSame(
            '',
            EraRemarkResolver::findServiceRemarkCode($fixturePath, 'DEMO-202290', '90853', 'U1', 'CO-18')
        );
    }
}
