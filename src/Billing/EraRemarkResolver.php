<?php

/*
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use RuntimeException;

final class EraRemarkResolver
{
    public static function findServiceRemarkCode(
        string $eraPath,
        string $claimId,
        string $procedureCode,
        string $modifier,
        string $denialCode
    ): string {
        static $cache = [];

        $normalizedDenialCode = strtoupper(trim($denialCode));
        $cacheKey = implode('|', [
            $eraPath,
            $claimId,
            strtoupper(trim($procedureCode)),
            strtoupper(trim($modifier)),
            $normalizedDenialCode,
        ]);
        if (array_key_exists($cacheKey, $cache)) {
            return $cache[$cacheKey];
        }
        if (!preg_match('/^(?:(CO|PR)-)?(\d+)$/', $normalizedDenialCode, $matches)) {
            return $cache[$cacheKey] = '';
        }
        $denialGroup = $matches[1] ?? '';
        $denialReasonCode = $matches[2];

        $remarkCode = '';
        $error = ParseERA::parseERA(
            $eraPath,
            static function (array &$claim) use (
                &$remarkCode,
                $claimId,
                $procedureCode,
                $modifier,
                $denialGroup,
                $denialReasonCode
            ): void {
                if (trim((string)($claim['our_claim_id'] ?? '')) !== $claimId) {
                    return;
                }

                foreach ($claim['svc'] ?? [] as $service) {
                    if (
                        strcasecmp(trim((string)($service['code'] ?? '')), trim($procedureCode)) === 0
                        && strcasecmp(trim((string)($service['mod'] ?? '')), trim($modifier)) === 0
                    ) {
                        $hasMatchingDenial = $denialReasonCode === '';
                        foreach ($service['adj'] ?? [] as $adjustment) {
                            if (
                                strtoupper(trim((string)($adjustment['reason_code'] ?? ''))) === $denialReasonCode
                                && ($denialGroup === ''
                                    || strtoupper(trim((string)($adjustment['group_code'] ?? ''))) === $denialGroup)
                            ) {
                                $hasMatchingDenial = true;
                                break;
                            }
                        }
                        if (!$hasMatchingDenial) {
                            continue;
                        }
                        $remarkCode = strtoupper(trim((string)($service['remark'] ?? '')));
                        if ($remarkCode !== '') {
                            return;
                        }
                    }
                }
            }
        );

        if ($error !== '') {
            throw new RuntimeException('Unable to parse 835 ERA ' . basename($eraPath) . ': ' . $error);
        }

        return $cache[$cacheKey] = $remarkCode;
    }
}
