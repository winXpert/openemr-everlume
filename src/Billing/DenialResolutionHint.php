<?php

/*
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class DenialResolutionHint
{
    public static function forRarc(string $rarc): string
    {
        return match (strtoupper(trim($rarc))) {
            'M76' => 'Verify the claim has a complete, valid diagnosis supported by the documentation and linked to the service; correct the claim and resubmit it.',
            'M51' => 'Verify the submitted procedure code against the medical record and payer requirements; correct it only if documentation supports the change, then submit a corrected claim.',
            'N286' => 'Verify the referring provider\'s primary identifier against provider records and payer requirements; correct it only if documentation supports the change, then submit a corrected claim.',
            default => '',
        };
    }
}
