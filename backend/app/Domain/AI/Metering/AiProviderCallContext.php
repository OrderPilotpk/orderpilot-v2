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
        public readonly ?string $requestedModel = null,
        public readonly ?string $transitionalVoiceModel = null,
        public readonly string $inputModality = 'text',
    ) {}

    public function forTurn(int $turnIndex): self
    {
        return new self(
            $this->businessId,
            $this->aiRunId,
            $this->conversationId,
            $this->providerMode,
            $turnIndex,
            $this->spendReservationId,
            $this->requestedModel,
            $this->transitionalVoiceModel,
            $this->inputModality
        );
    }

    public function withReservation(?string $reservationId): self
    {
        return new self(
            $this->businessId,
            $this->aiRunId,
            $this->conversationId,
            $this->providerMode,
            $this->turnIndex,
            $reservationId,
            $this->requestedModel,
            $this->transitionalVoiceModel,
            $this->inputModality
        );
    }

    public function withRequestedModel(string $requestedModel): self
    {
        return new self(
            $this->businessId,
            $this->aiRunId,
            $this->conversationId,
            $this->providerMode,
            $this->turnIndex,
            $this->spendReservationId,
            $requestedModel,
            $this->transitionalVoiceModel,
            $this->inputModality
        );
    }

    public function withInputModality(string $inputModality): self
    {
        return new self(
            $this->businessId,
            $this->aiRunId,
            $this->conversationId,
            $this->providerMode,
            $this->turnIndex,
            $this->spendReservationId,
            $this->requestedModel,
            $this->transitionalVoiceModel,
            $inputModality
        );
    }
}
