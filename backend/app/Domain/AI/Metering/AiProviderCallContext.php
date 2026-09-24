<?php

namespace App\Domain\AI\Metering;

class AiProviderCallContext
{
    public function __construct(
        public readonly string $businessId,
        public readonly ?string $aiRunId = null,
        public readonly ?string $conversationId = null,
        public readonly ?string $providerMode = null,
        public readonly ?int $turnIndex = null,
        public readonly ?string $spendReservationId = null,
    ) {}

    public function forTurn(int $turnIndex): self
    {
        return new self($this->businessId, $this->aiRunId, $this->conversationId, $this->providerMode, $turnIndex, $this->spendReservationId);
    }

    public function withReservation(?string $reservationId): self
    {
        return new self($this->businessId, $this->aiRunId, $this->conversationId, $this->providerMode, $this->turnIndex, $reservationId);
    }
}
