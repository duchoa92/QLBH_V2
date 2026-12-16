<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\CustomerVisit;

/** Keep historical face recognitions from retaining an identity after its face profile changes. */
final class CustomerVisitIdentity
{
    /**
     * Visit records do not retain a descriptor after they have been named, so
     * they cannot be verified after the customer's face data changes. Clear
     * every association, including staff assignments that may have been wrong.
     */
    public static function clearCustomerVisits(int $customerId): int
    {
        return CustomerVisit::query()
            ->where('customer_id', $customerId)
            ->update(['customer_id' => null, 'recognized' => false]);
    }
}
