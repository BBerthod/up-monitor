<?php

namespace App\Services\DataForSeo;

use App\Models\DataForSeoSpend;

/** A paid DataForSEO call: the provider response and its ledger row. */
final readonly class PaidCall
{
    /** @param  array<string, mixed>  $response */
    public function __construct(public array $response, public DataForSeoSpend $spend) {}
}
