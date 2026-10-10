<?php

namespace App\Console\Commands;

use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Plan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use JsonException;
use LogicException;
use Throwable;

final class ProvisionSubscriptionPlanVersionsCommand extends Command
{
    private const MAX_MANIFEST_BYTES = 1_048_576;

    protected $signature = 'subscription:provision-plan-versions
                            {--file= : Path to an explicitly approved JSON manifest}
                            {--apply : Create validated versions; omitted means dry-run}';

    protected $description = 'Validate and safely provision immutable Monthly subscription plan versions from an approved manifest.';

    protected $help = <<<'HELP'
Validate an approved manifest without writing:
  php artisan subscription:provision-plan-versions --file=/secure/local/approved-plan-versions.json

Apply the same validated manifest atomically:
  php artisan subscription:provision-plan-versions --file=/secure/local/approved-plan-versions.json --apply

The JSON document must contain exactly one non-empty "versions" array. Pricing is never inferred from legacy plan records.
HELP;

    public function handle(SubscriptionPlanVersionService $versions): int
    {
        $apply = (bool) $this->option('apply');

        try {
            $rows = $this->readManifest((string) $this->option('file'));
        } catch (LogicException $exception) {
            $this->render([['plan' => 'manifest', 'effective_from' => '-', 'status' => 'ERROR', 'detail' => $exception->getMessage()]], $apply);

            return self::FAILURE;
        }

        [$items, $results] = $this->validateRows($rows);
        $this->validateManifestWindows($items, $results);

        if ($this->hasFailure($results)) {
            $this->render($results, $apply);

            return self::FAILURE;
        }

        $assessment = $this->assessExisting($items);
        $results = $this->mergeAssessment($results, $assessment, $apply ? 'VALID' : 'WOULD_CREATE');
        if ($this->hasFailure($results)) {
            $this->render($results, $apply);

            return self::FAILURE;
        }

        if (! $apply) {
            $this->render($results, false);

            return self::SUCCESS;
        }

        try {
            $results = DB::transaction(function () use ($items, $results, $versions): array {
                $planIds = collect($items)->pluck('plan_id')->unique()->sort()->values();
                $actorIds = collect($items)->pluck('actor_id')->unique()->sort()->values();

                Plan::query()->whereIn('id', $planIds)->orderBy('id')->lockForUpdate()->get();
                User::query()->whereIn('id', $actorIds)->orderBy('id')->lockForUpdate()->get();
                SubscriptionPlanVersion::query()
                    ->whereIn('plan_id', $planIds)
                    ->orderBy('plan_id')
                    ->orderBy('effective_from')
                    ->lockForUpdate()
                    ->get();

                $lockedAssessment = $this->assessExisting($items);
                if (collect($lockedAssessment)->contains(fn (array $row): bool => $row['status'] === 'CONFLICT')) {
                    throw new ProvisionSubscriptionPlanManifestConflict($lockedAssessment);
                }

                foreach ($items as $index => $item) {
                    if (($lockedAssessment[$index]['status'] ?? null) === 'EXISTING') {
                        $results[$index] = $lockedAssessment[$index];
                        continue;
                    }

                    $versions->create(
                        $item['plan_id'],
                        $item['terms'],
                        $item['effective_from'],
                        $item['reason'],
                        $item['effective_until'],
                        $item['actor_id'],
                    );
                    $results[$index] = $this->result($item, 'CREATED', 'Immutable plan version created.');
                }

                return $results;
            });
        } catch (ProvisionSubscriptionPlanManifestConflict $exception) {
            $results = $this->mergeAssessment($results, $exception->assessment, 'VALID');
            $this->render($results, true);

            return self::FAILURE;
        } catch (Throwable) {
            foreach ($items as $index => $item) {
                if (($results[$index]['status'] ?? null) !== 'EXISTING') {
                    $results[$index] = $this->result($item, 'ERROR', 'Manifest transaction rolled back; no versions were created.');
                }
            }
            $this->render($results, true);

            return self::FAILURE;
        }

        $this->render($results, true);

        return self::SUCCESS;
    }

    /** @return array<int, object> */
    private function readManifest(string $path): array
    {
        if ($path === '') {
            throw new LogicException('A manifest path is required via --file.');
        }
        if (! is_file($path) || ! is_readable($path)) {
            throw new LogicException('The manifest file is not readable.');
        }
        $size = filesize($path);
        if ($size === false || $size > self::MAX_MANIFEST_BYTES) {
            throw new LogicException('The manifest exceeds the 1 MiB safety limit.');
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new LogicException('The manifest file could not be read.');
        }

        try {
            $manifest = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new LogicException('The manifest is not valid JSON.');
        }

        if (! is_object($manifest) || array_keys(get_object_vars($manifest)) !== ['versions'] || ! is_array($manifest->versions) || $manifest->versions === []) {
            throw new LogicException('The manifest must contain exactly one non-empty versions array.');
        }

        return $manifest->versions;
    }

    /**
     * @param  array<int, object>  $rows
     * @return array{0:array<int,array<string,mixed>>,1:array<int,array<string,string>>}
     */
    private function validateRows(array $rows): array
    {
        $items = [];
        $results = [];
        $allowed = ['plan_id', 'price_minor', 'currency', 'staff_limit', 'features_snapshot', 'effective_from', 'effective_until', 'reason', 'approved_actor_id'];
        $required = ['plan_id', 'price_minor', 'currency', 'staff_limit', 'features_snapshot', 'effective_from', 'reason', 'approved_actor_id'];

        foreach ($rows as $index => $row) {
            $label = 'row '.($index + 1);
            try {
                if (! is_object($row)) {
                    throw new LogicException('Each versions entry must be a JSON object.');
                }
                $values = get_object_vars($row);
                $unknown = array_diff(array_keys($values), $allowed);
                $missing = array_diff($required, array_keys($values));
                if ($unknown !== [] || $missing !== []) {
                    throw new LogicException('Required fields are missing or unknown fields are present.');
                }

                $planId = trim((string) $values['plan_id']);
                $label = $planId !== '' ? $planId : $label;
                if ($planId === '' || mb_strlen($planId) > 255 || ! Plan::query()->whereKey($planId)->exists()) {
                    throw new LogicException('Referenced legacy plan does not exist.');
                }
                if (! is_int($values['price_minor']) || $values['price_minor'] < 0) {
                    throw new LogicException('price_minor must be a non-negative integer.');
                }
                if (! is_string($values['currency']) || ! preg_match('/^[A-Z]{3}$/', $values['currency'])) {
                    throw new LogicException('currency must be an uppercase three-letter code.');
                }
                if (! is_int($values['staff_limit']) || $values['staff_limit'] < 0) {
                    throw new LogicException('staff_limit must be a non-negative integer.');
                }
                if (! is_object($values['features_snapshot'])) {
                    throw new LogicException('features_snapshot must be a JSON object.');
                }
                $features = json_decode(json_encode($values['features_snapshot'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
                $reason = is_string($values['reason']) ? trim($values['reason']) : '';
                if ($reason === '' || mb_strlen($reason) > 500) {
                    throw new LogicException('reason must contain between 1 and 500 characters.');
                }
                $actorId = is_string($values['approved_actor_id']) ? trim($values['approved_actor_id']) : '';
                if (! Str::isUuid($actorId) || ! User::query()->whereKey($actorId)->where('is_superadmin', true)->exists()) {
                    throw new LogicException('approved_actor_id must identify an existing SuperAdmin user.');
                }

                $effectiveFrom = $this->timestamp($values['effective_from'], 'effective_from');
                $effectiveUntil = array_key_exists('effective_until', $values) && $values['effective_until'] !== null
                    ? $this->timestamp($values['effective_until'], 'effective_until')
                    : null;
                if ($effectiveUntil !== null && $effectiveUntil->lessThanOrEqualTo($effectiveFrom)) {
                    throw new LogicException('effective_until must be after effective_from.');
                }

                $items[$index] = [
                    'plan_id' => $planId,
                    'terms' => [
                        'price_minor' => $values['price_minor'],
                        'currency' => $values['currency'],
                        'staff_limit' => $values['staff_limit'],
                        'features_snapshot' => $features,
                    ],
                    'effective_from' => $effectiveFrom,
                    'effective_until' => $effectiveUntil,
                    'reason' => $reason,
                    'actor_id' => $actorId,
                ];
                $results[$index] = $this->result($items[$index], 'VALID', 'Manifest entry is valid.');
            } catch (Throwable $exception) {
                $results[$index] = ['plan' => $label, 'effective_from' => '-', 'status' => 'ERROR', 'detail' => $exception->getMessage()];
            }
        }

        ksort($results);

        return [$items, $results];
    }

    /** @param array<int,array<string,mixed>> $items @param array<int,array<string,string>> $results */
    private function validateManifestWindows(array $items, array &$results): void
    {
        $indexes = array_keys($items);
        for ($left = 0; $left < count($indexes); $left++) {
            for ($right = $left + 1; $right < count($indexes); $right++) {
                $firstIndex = $indexes[$left];
                $secondIndex = $indexes[$right];
                $first = $items[$firstIndex];
                $second = $items[$secondIndex];
                if ($first['plan_id'] !== $second['plan_id'] || ! $this->overlaps($first, $second)) {
                    continue;
                }
                $results[$firstIndex] = $this->result($first, 'CONFLICT', 'Manifest contains overlapping or duplicate intent for this plan.');
                $results[$secondIndex] = $this->result($second, 'CONFLICT', 'Manifest contains overlapping or duplicate intent for this plan.');
            }
        }
    }

    /** @param array<int,array<string,mixed>> $items @return array<int,array<string,string>> */
    private function assessExisting(array $items): array
    {
        $existing = SubscriptionPlanVersion::query()
            ->whereIn('plan_id', collect($items)->pluck('plan_id')->unique())
            ->orderBy('plan_id')
            ->orderBy('effective_from')
            ->get()
            ->groupBy('plan_id');
        $assessment = [];

        foreach ($items as $index => $item) {
            $versions = $existing->get($item['plan_id'], collect());
            $identical = $versions->first(fn (SubscriptionPlanVersion $version): bool => $this->identical($item, $version));
            if ($identical !== null) {
                $assessment[$index] = $this->result($item, 'EXISTING', 'An identical immutable version already exists.');
                continue;
            }
            $overlap = $versions->first(fn (SubscriptionPlanVersion $version): bool => $this->overlaps($item, [
                'effective_from' => CarbonImmutable::instance($version->effective_from),
                'effective_until' => $version->effective_until ? CarbonImmutable::instance($version->effective_until) : null,
            ]));
            $assessment[$index] = $overlap === null
                ? $this->result($item, 'VALID', 'No existing version conflicts with this intent.')
                : $this->result($item, 'CONFLICT', 'An existing version overlaps or differs from the intended immutable terms.');
        }

        return $assessment;
    }

    /** @param array<string,mixed> $item */
    private function identical(array $item, SubscriptionPlanVersion $version): bool
    {
        return (int) $version->price_minor === $item['terms']['price_minor']
            && strtoupper((string) $version->currency) === $item['terms']['currency']
            && (int) $version->staff_limit === $item['terms']['staff_limit']
            && $this->canonical($version->features_snapshot ?? []) === $this->canonical($item['terms']['features_snapshot'])
            && $this->sameTimestamp(CarbonImmutable::instance($version->effective_from), $item['effective_from'])
            && (($version->effective_until === null && $item['effective_until'] === null)
                || ($version->effective_until !== null && $item['effective_until'] !== null && $this->sameTimestamp(CarbonImmutable::instance($version->effective_until), $item['effective_until'])))
            && (string) $version->reason === $item['reason']
            && (string) $version->created_by === $item['actor_id'];
    }

    /** @param array<string,mixed> $first @param array<string,mixed> $second */
    private function overlaps(array $first, array $second): bool
    {
        return ($second['effective_until'] === null || $first['effective_from']->lessThan($second['effective_until']))
            && ($first['effective_until'] === null || $second['effective_from']->lessThan($first['effective_until']));
    }

    private function timestamp(mixed $value, string $field): CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/', $value)) {
            throw new LogicException("{$field} must be an ISO-8601 timestamp with an explicit timezone and whole-second precision.");
        }
        try {
            $timestamp = CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw new LogicException("{$field} is not a valid timestamp.");
        }
        if ($timestamp->format(str_ends_with($value, 'Z') ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:sP') !== $value) {
            throw new LogicException("{$field} is not a valid calendar timestamp.");
        }

        return $timestamp->utc();
    }

    /** @param array<string,mixed> $item @return array<string,string> */
    private function result(array $item, string $status, string $detail): array
    {
        return [
            'plan' => $item['plan_id'],
            'effective_from' => $item['effective_from']->toIso8601String(),
            'status' => $status,
            'detail' => $detail,
        ];
    }

    /** @param array<int,array<string,string>> $results @param array<int,array<string,string>> $assessment @return array<int,array<string,string>> */
    private function mergeAssessment(array $results, array $assessment, string $validStatus): array
    {
        foreach ($assessment as $index => $row) {
            if ($row['status'] === 'VALID') {
                $row['status'] = $validStatus;
                $row['detail'] = $validStatus === 'WOULD_CREATE' ? 'Would create one immutable version.' : $row['detail'];
            }
            $results[$index] = $row;
        }
        ksort($results);

        return $results;
    }

    /** @param array<int,array<string,string>> $results */
    private function hasFailure(array $results): bool
    {
        return collect($results)->contains(fn (array $result): bool => in_array($result['status'], ['CONFLICT', 'ERROR'], true));
    }

    /** @param array<int,array<string,string>> $results */
    private function render(array $results, bool $apply): void
    {
        ksort($results);
        $this->table(['Plan', 'Effective from', 'Result', 'Detail'], array_values($results));
        $counts = collect(['VALID', 'WOULD_CREATE', 'CREATED', 'EXISTING', 'CONFLICT', 'ERROR'])
            ->mapWithKeys(fn (string $status): array => [strtolower($status) => collect($results)->where('status', $status)->count()]);
        $this->info(sprintf(
            'Plan version provisioning (%s): valid=%d, would_create=%d, created=%d, existing=%d, conflict=%d, error=%d.',
            $apply ? 'apply' : 'dry-run',
            $counts['valid'],
            $counts['would_create'],
            $counts['created'],
            $counts['existing'],
            $counts['conflict'],
            $counts['error'],
        ));
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
        }
        ksort($value);

        return array_map(fn (mixed $item): mixed => $this->canonical($item), $value);
    }

    private function sameTimestamp(CarbonImmutable $first, CarbonImmutable $second): bool
    {
        return $first->utc()->getTimestamp() === $second->utc()->getTimestamp();
    }
}

final class ProvisionSubscriptionPlanManifestConflict extends LogicException
{
    /** @param array<int,array<string,string>> $assessment */
    public function __construct(public readonly array $assessment)
    {
        parent::__construct('The manifest conflicts with plan versions created during provisioning.');
    }
}
