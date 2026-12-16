<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CustomerVisit;

/** Keep historical face recognitions from retaining an identity after its face profile changes. */
final class CustomerVisitIdentity
{
    /**
     * Face-recognized visits do not retain their descriptor, so they cannot be
     * safely reassigned after an enrollment is replaced or withdrawn. Clear
     * only automatic matches; staff-linked unknown visits are separate facts.
     */
    public static function clearRecognizedVisits(int $customerId): int
    {
        return CustomerVisit::query()
            ->where('customer_id', $customerId)
            ->where('recognized', true)
            ->update(['customer_id' => null, 'recognized' => false]);
    }
}
