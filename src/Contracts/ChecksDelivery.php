<?php

namespace Aisenger\HubConnector\Contracts;

/**
 * Optional: implement this next to Commerce when your store can say where and when it
 * delivers. The assistant asks before sending a checkout link ("can you deliver to 682020
 * tomorrow?") and repeats your answer; it never guesses delivery areas, dates or charges.
 * Time slots always come from here, live, so a full slot is never offered.
 *
 * The query has any of:
 *  - postalCode: ?string
 *  - location: ?array{latitude: float, longitude: float, name: ?string, address: ?string}
 *  - date: ?string, YYYY-MM-DD in your store's timezone
 *  - items: list<array{productId: string, variantId: ?string, quantity: int}>
 *
 * Answer with:
 *  - deliverable: bool
 *  - earliestDate: ?string, YYYY-MM-DD
 *  - dates (optional): list of YYYY-MM-DD you can deliver on
 *  - slots (optional): list<array{value: string, label: string}> for the asked date, or the
 *    earliest one
 *  - charge: ?array, built with Hub::money()
 *  - message: ?string, your words for the customer, e.g. "Same-day orders close at 2 PM"
 */
interface ChecksDelivery
{
    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function checkDelivery(array $query): array;
}
