<?php

namespace App\Domain\CommercialBilling\Payg;

use App\Models\PaygPricingSetting;
use Carbon\CarbonInterface;

/** The PAYG terms in force at some moment: either a SuperAdmin version or the built-in defaults (id null, version 0). */
final class PaygPricingTerms
{
    public function __construct(
        public readonly ?string $id,
        public readonly int $version,
        public readonly int $commissionBasisPoints,
        public readonly int $maxFeeMinor,
        public readonly int $minimumTopupMinor,
        public readonly ?CarbonInterface $effectiveFrom,
    ) {}

    public static function fromRow(PaygPricingSetting $row): self
    {
        return new self((string) $row->id, (int) $row->version, (int) $row->commission_basis_points, (int) $row->max_fee_minor, (int) $row->minimum_topup_minor, $row->effective_from);
    }

    public function sameTermsAs(self $other): bool
    {
        return $this->commissionBasisPoints === $other->commissionBasisPoints
            && $this->maxFeeMinor === $other->maxFeeMinor
            && $this->minimumTopupMinor === $other->minimumTopupMinor;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'version' => $this->version,
            'source' => $this->id === null ? 'built_in_default' : 'superadmin',
            'commission_basis_points' => $this->commissionBasisPoints,
            'commission_percent' => rtrim(rtrim(number_format($this->commissionBasisPoints / 100, 2, '.', ''), '0'), '.'),
            'max_fee_minor' => $this->maxFeeMinor,
            'minimum_topup_minor' => $this->minimumTopupMinor,
            'effective_from' => $this->effectiveFrom?->toIso8601String(),
        ];
    }
}
