<?php

namespace App\Domain\CommercialBilling;

use App\Models\CommercialReceivingAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CommercialReceivingAccountService
{
    public function __construct(
        private readonly CommercialPlatformPolicyAuditService $audit,
    ) {}

    /**
     * List all receiving accounts for SuperAdmin administration (active and inactive).
     * Ordered deterministically: display_order ASC, created_at ASC, id ASC.
     *
     * @return Collection<int, CommercialReceivingAccount>
     */
    public function listAdminAccounts(): Collection
    {
        return CommercialReceivingAccount::query()
            ->orderBy('display_order', 'asc')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get();
    }

    /**
     * List active receiving accounts formatted for tenant (restaurant owner/manager).
     * Contains only safe payment instruction fields.
     * Ordered deterministically: display_order ASC, created_at ASC, id ASC.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listActiveTenantAccounts(): array
    {
        return CommercialReceivingAccount::query()
            ->where('is_active', true)
            ->orderBy('display_order', 'asc')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn (CommercialReceivingAccount $account): array => [
                'id' => $account->id,
                'method' => $account->method,
                'label' => $account->label,
                'provider_name' => $account->provider_name,
                'account_title' => $account->account_title,
                'account_number' => $account->account_number,
                'iban' => $account->iban,
                'raast_id' => $account->raast_id,
                'instructions' => $account->instructions,
            ])
            ->values()
            ->all();
    }

    /**
     * The payment methods that currently have at least one active, complete receiving account (where a customer can really send
     * money). "Complete" repeats the creation rules: a title, and a bank name with an account number or IBAN, or a Raast ID, or a
     * wallet number, depending on the method.
     *
     * @return array<int, string>
     */
    public function activeMethods(): array
    {
        return CommercialReceivingAccount::query()
            ->where('is_active', true)
            ->get()
            ->filter(fn (CommercialReceivingAccount $account): bool => $this->isComplete($account))
            ->pluck('method')
            ->unique()
            ->values()
            ->all();
    }

    private function isComplete(CommercialReceivingAccount $account): bool
    {
        $filled = fn (?string $value): bool => $value !== null && trim($value) !== '';
        if (! $filled($account->account_title)) {
            return false;
        }

        return match ($account->method) {
            CommercialReceivingAccount::METHOD_BANK_TRANSFER => $filled($account->provider_name) && ($filled($account->account_number) || $filled($account->iban)),
            CommercialReceivingAccount::METHOD_RAAST => $filled($account->raast_id),
            CommercialReceivingAccount::METHOD_EASYPAISA, CommercialReceivingAccount::METHOD_JAZZCASH => $filled($account->account_number),
            default => false,
        };
    }

    /**
     * Returns snapshot of active receiving accounts for statement finalization.
     * Ordered deterministically: display_order ASC, created_at ASC, id ASC.
     * Only display/payment fields. No is_active, timestamps, or audit metadata.
     * Returns [] if none configured.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getActiveSnapshot(): array
    {
        return CommercialReceivingAccount::query()
            ->where('is_active', true)
            ->orderBy('display_order', 'asc')
            ->orderBy('created_at', 'asc')
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn (CommercialReceivingAccount $account): array => [
                'method' => $account->method,
                'label' => $account->label,
                'provider_name' => $account->provider_name,
                'account_title' => $account->account_title,
                'account_number' => $account->account_number,
                'iban' => $account->iban,
                'raast_id' => $account->raast_id,
                'instructions' => $account->instructions,
            ])
            ->values()
            ->all();
    }

    /**
     * Create a new commercial receiving destination.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, string $reason, ?string $actorId = null): CommercialReceivingAccount
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_REASON_REQUIRED: A non-empty reason is required to create a receiving account.');
        }

        $validated = $this->validateAndNormalize($data, isCreate: true);

        return DB::transaction(function () use ($validated, $reason, $actorId): CommercialReceivingAccount {
            $account = CommercialReceivingAccount::create($validated);

            $this->audit->record(
                action: 'receiving_account_created',
                reason: $reason,
                actorId: $actorId,
                oldValues: null,
                newValues: $this->auditRepresentation($account)
            );

            return $account->fresh();
        });
    }

    /**
     * Update an existing commercial receiving destination.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(CommercialReceivingAccount $account, array $data, string $reason, ?string $actorId = null): CommercialReceivingAccount
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_REASON_REQUIRED: A non-empty reason is required to update a receiving account.');
        }

        $validated = $this->validateAndNormalize($data, isCreate: false, existing: $account);

        return DB::transaction(function () use ($account, $validated, $reason, $actorId): CommercialReceivingAccount {
            $oldValues = $this->auditRepresentation($account);

            $action = 'receiving_account_updated';
            if (array_key_exists('is_active', $validated) && $validated['is_active'] !== $account->is_active) {
                $action = $validated['is_active'] ? 'receiving_account_reactivated' : 'receiving_account_deactivated';
            }

            $account->fill($validated);
            $account->save();

            $newValues = $this->auditRepresentation($account);

            $this->audit->record(
                action: $action,
                reason: $reason,
                actorId: $actorId,
                oldValues: $oldValues,
                newValues: $newValues
            );

            return $account->fresh();
        });
    }

    /**
     * Format account for SuperAdmin response.
     *
     * @return array<string, mixed>
     */
    public function formatAdminAccount(CommercialReceivingAccount $account): array
    {
        return [
            'id' => $account->id,
            'method' => $account->method,
            'label' => $account->label,
            'provider_name' => $account->provider_name,
            'account_title' => $account->account_title,
            'account_number' => $account->account_number,
            'iban' => $account->iban,
            'raast_id' => $account->raast_id,
            'instructions' => $account->instructions,
            'is_active' => (bool) $account->is_active,
            'display_order' => (int) $account->display_order,
            'created_at' => $account->created_at?->toIso8601String(),
            'updated_at' => $account->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validateAndNormalize(array $data, bool $isCreate, ?CommercialReceivingAccount $existing = null): array
    {
        $normalized = [];
        $methodChanged = false;

        // Method resolution
        if ($isCreate || array_key_exists('method', $data)) {
            $method = (string) ($data['method'] ?? '');
            if (! in_array($method, CommercialReceivingAccount::SUPPORTED_METHODS, true)) {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_INVALID_METHOD: Unsupported receiving account method.');
            }
            $normalized['method'] = $method;
            if ($existing !== null && $method !== $existing->method) {
                $methodChanged = true;
            }
        } else {
            $method = $existing?->method ?? '';
        }

        // Label
        if ($isCreate || array_key_exists('label', $data)) {
            $label = trim((string) ($data['label'] ?? ''));
            if ($label === '') {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_LABEL_REQUIRED: Label is required.');
            }
            if (mb_strlen($label) > 100) {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_LABEL_TOO_LONG: Label cannot exceed 100 characters.');
            }
            $normalized['label'] = $label;
        }

        // Account title
        if ($isCreate || array_key_exists('account_title', $data)) {
            $title = trim((string) ($data['account_title'] ?? ''));
            if ($title === '') {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_TITLE_REQUIRED: Account title is required.');
            }
            if (mb_strlen($title) > 120) {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_TITLE_TOO_LONG: Account title cannot exceed 120 characters.');
            }
            $normalized['account_title'] = $title;
        }

        // Provider name
        if (array_key_exists('provider_name', $data)) {
            $provider = $data['provider_name'] !== null ? trim((string) $data['provider_name']) : null;
            $normalized['provider_name'] = $provider === '' ? null : $provider;
        } elseif ($methodChanged) {
            // Clear old bank/wallet provider name when method changed unless explicitly supplied
            $normalized['provider_name'] = null;
        }

        // Account number
        if (array_key_exists('account_number', $data)) {
            $accountNumber = $data['account_number'] !== null ? trim((string) $data['account_number']) : null;
            $normalized['account_number'] = $accountNumber === '' ? null : $accountNumber;
        }

        // IBAN
        if (array_key_exists('iban', $data)) {
            $iban = $data['iban'] !== null ? trim((string) $data['iban']) : null;
            $normalized['iban'] = $iban === '' ? null : $iban;
        }

        // Raast ID
        if (array_key_exists('raast_id', $data)) {
            $raastId = $data['raast_id'] !== null ? trim((string) $data['raast_id']) : null;
            $normalized['raast_id'] = $raastId === '' ? null : $raastId;
        }

        // Instructions
        if (array_key_exists('instructions', $data)) {
            $instructions = $data['instructions'] !== null ? trim((string) $data['instructions']) : null;
            $normalized['instructions'] = $instructions === '' ? null : $instructions;
        }

        // is_active
        if (array_key_exists('is_active', $data)) {
            $normalized['is_active'] = (bool) $data['is_active'];
        } elseif ($isCreate) {
            $normalized['is_active'] = true;
        }

        // display_order
        if (array_key_exists('display_order', $data)) {
            $order = (int) $data['display_order'];
            if ($order < 0) {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_ORDER_INVALID: Display order must be 0 or greater.');
            }
            $normalized['display_order'] = $order;
        } elseif ($isCreate) {
            $normalized['display_order'] = 0;
        }

        // Enforce method-specific field clearing when method changes or on creation
        $effectiveMethod = $normalized['method'] ?? $existing?->method;

        if ($effectiveMethod === CommercialReceivingAccount::METHOD_BANK_TRANSFER) {
            $normalized['raast_id'] = null;
        } elseif ($effectiveMethod === CommercialReceivingAccount::METHOD_RAAST) {
            $normalized['account_number'] = null;
            $normalized['iban'] = null;
        } elseif (in_array($effectiveMethod, [CommercialReceivingAccount::METHOD_EASYPAISA, CommercialReceivingAccount::METHOD_JAZZCASH], true)) {
            $normalized['iban'] = null;
            $normalized['raast_id'] = null;
        }

        // Compute final merged state for full validation
        $finalMethod = $normalized['method'] ?? $existing?->method;
        $finalTitle = array_key_exists('account_title', $normalized) ? $normalized['account_title'] : $existing?->account_title;
        $finalProvider = array_key_exists('provider_name', $normalized) ? $normalized['provider_name'] : $existing?->provider_name;
        $finalAccountNumber = array_key_exists('account_number', $normalized) ? $normalized['account_number'] : $existing?->account_number;
        $finalIban = array_key_exists('iban', $normalized) ? $normalized['iban'] : $existing?->iban;
        $finalRaastId = array_key_exists('raast_id', $normalized) ? $normalized['raast_id'] : $existing?->raast_id;

        if ($finalTitle === null || trim($finalTitle) === '') {
            throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_TITLE_REQUIRED: Account title is required.');
        }

        if ($finalMethod === CommercialReceivingAccount::METHOD_BANK_TRANSFER) {
            if ($finalProvider === null || trim($finalProvider) === '') {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_PROVIDER_REQUIRED: Provider/Bank name is required for bank transfer.');
            }
            $hasNumber = $finalAccountNumber !== null && trim($finalAccountNumber) !== '';
            $hasIban = $finalIban !== null && trim($finalIban) !== '';
            if (! $hasNumber && ! $hasIban) {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_BANK_DETAILS_REQUIRED: Bank transfer receiving accounts require either an account number or IBAN.');
            }
        } elseif ($finalMethod === CommercialReceivingAccount::METHOD_RAAST) {
            if ($finalRaastId === null || trim($finalRaastId) === '') {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_RAAST_ID_REQUIRED: Raast receiving accounts require a valid Raast ID.');
            }
        } elseif (in_array($finalMethod, [CommercialReceivingAccount::METHOD_EASYPAISA, CommercialReceivingAccount::METHOD_JAZZCASH], true)) {
            if ($finalAccountNumber === null || trim($finalAccountNumber) === '') {
                throw new InvalidArgumentException('COMMERCIAL_RECEIVING_ACCOUNT_WALLET_NUMBER_REQUIRED: Wallet receiving accounts require a mobile/wallet account number.');
            }
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function auditRepresentation(CommercialReceivingAccount $account): array
    {
        return [
            'id' => $account->id,
            'method' => $account->method,
            'label' => $account->label,
            'provider_name' => $account->provider_name,
            'account_title' => $account->account_title,
            'account_number' => $account->account_number,
            'iban' => $account->iban,
            'raast_id' => $account->raast_id,
            'instructions' => $account->instructions,
            'is_active' => (bool) $account->is_active,
            'display_order' => (int) $account->display_order,
        ];
    }
}
