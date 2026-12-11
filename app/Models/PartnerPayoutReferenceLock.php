<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Serializes manual payout reference decisions before the immutable payout
 * record is written. It is a concurrency guard, not a financial ledger row.
 */
#[Fillable(['payment_reference'])]
class PartnerPayoutReferenceLock extends Model {}
