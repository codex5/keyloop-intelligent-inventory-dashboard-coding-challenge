<?php

namespace App\Services;

use App\Domain\Aging;
use App\Enums\ActionStatus;
use App\Enums\SortOrder;
use App\Enums\VehicleStatus;
use App\Exceptions\ApiProblem;
use App\Models\Dealership;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleAction;
use App\Support\Clock;
use App\Support\Metrics;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/** Use cases. Business rules live here; controllers stay thin. */
class InventoryService
{
    public function __construct(private readonly int $threshold) {}

    public function threshold(): int
    {
        return $this->threshold;
    }

    // -- access -------------------------------------------------------------------

    /**
     * A dealership the user may not see is reported exactly like one that does not exist,
     * so the API never confirms which dealership ids are real.
     */
    public function requireDealership(User $user, int $dealershipId): Dealership
    {
        $dealership = $user->canSeeDealership($dealershipId) ? Dealership::find($dealershipId) : null;
        if ($dealership === null) {
            throw ApiProblem::notFound("Dealership {$dealershipId} does not exist.");
        }

        return $dealership;
    }

    public function requireVehicle(User $user, int $dealershipId, int $vehicleId): Vehicle
    {
        $this->requireDealership($user, $dealershipId);
        $vehicle = Vehicle::where('dealership_id', $dealershipId)->find($vehicleId);
        if ($vehicle === null) {
            throw ApiProblem::notFound("Vehicle {$vehicleId} is not in dealership {$dealershipId}.");
        }

        return $vehicle;
    }

    /** @return Collection<int, Dealership> */
    public function dealershipsFor(User $user): Collection
    {
        return Dealership::whereIn('id', $user->visibleDealershipIds())->orderBy('id')->get();
    }

    // -- queries ------------------------------------------------------------------

    public function search(User $user, int $dealershipId, VehicleFilter $f, int $page, int $pageSize): LengthAwarePaginator
    {
        $this->requireDealership($user, $dealershipId);
        $q = $this->filtered($dealershipId, $f)->with('currentAction');

        match ($f->sort) {
            SortOrder::AgeDesc => $q->orderBy('stocked_on')->orderBy('id'),
            SortOrder::AgeAsc => $q->orderByDesc('stocked_on')->orderByDesc('id'),
            SortOrder::PriceDesc => $q->orderByDesc('list_price')->orderBy('id'),
            SortOrder::PriceAsc => $q->orderBy('list_price')->orderBy('id'),
        };

        return $q->paginate(perPage: $pageSize, page: $page);
    }

    /** Vehicles of one dealership that match a filter; shared by the list and the summary. */
    private function filtered(int $dealershipId, VehicleFilter $f): Builder
    {
        $today = Clock::today();
        $q = Vehicle::query()->where('dealership_id', $dealershipId);

        if ($f->status !== null) {
            $q->where('status', $f->status);
        } elseif (! $f->includeSold) {
            $q->where('status', '!=', VehicleStatus::Sold);
        }
        if ($f->make) {
            $q->whereRaw('LOWER(make) = ?', [mb_strtolower(trim($f->make))]);
        }
        if ($f->model) {
            $q->whereRaw('LOWER(model) = ?', [mb_strtolower(trim($f->model))]);
        }
        // Age filters become date ranges on stocked_on, so they use the index.
        if ($f->minAgeDays !== null) {
            $q->whereDate('stocked_on', '<=', Aging::stockedOnOrBeforeForMinAge($f->minAgeDays, $today));
        }
        if ($f->maxAgeDays !== null) {
            $q->whereDate('stocked_on', '>=', Aging::stockedOnOrAfterForMaxAge($f->maxAgeDays, $today));
        }
        if ($f->agingOnly) {
            $q->whereDate('stocked_on', '<', Aging::agingCutoff($today, $this->threshold));
        }
        if ($f->actionStatus === VehicleFilter::NO_ACTION) {
            $q->whereDoesntHave('actions');
        } elseif ($f->actionStatus !== null) {
            $q->whereHas('currentAction', fn (Builder $a) => $a->where('status', $f->actionStatus));
        }

        return $q;
    }

    /** @return list<array{make: string, models: list<string>, count: int}> */
    public function facets(User $user, int $dealershipId): array
    {
        $this->requireDealership($user, $dealershipId);
        $rows = Vehicle::query()
            ->selectRaw('make, model, COUNT(*) AS n')
            ->where('dealership_id', $dealershipId)
            ->where('status', '!=', VehicleStatus::Sold)
            ->groupBy('make', 'model')
            ->orderBy('make')->orderBy('model')
            ->get();

        $grouped = [];
        foreach ($rows as $r) {
            $grouped[$r->make] ??= ['make' => $r->make, 'models' => [], 'count' => 0];
            $grouped[$r->make]['models'][] = $r->model;
            $grouped[$r->make]['count'] += (int) $r->n;
        }

        return array_values($grouped);
    }

    /** Figures for the dashboard tiles, over the vehicles that match the filter (all unsold by default). */
    public function summary(User $user, int $dealershipId, VehicleFilter $f = new VehicleFilter): array
    {
        $this->requireDealership($user, $dealershipId);
        $today = Clock::today();
        $cutoff = Aging::agingCutoff($today, $this->threshold)->toDateString();

        $row = $this->filtered($dealershipId, $f)
            ->selectRaw(
                'COUNT(*) AS total, COALESCE(SUM(list_price), 0) AS total_value, '
                .'COALESCE(SUM(CASE WHEN stocked_on < ? THEN 1 ELSE 0 END), 0) AS aging, '
                .'COALESCE(SUM(CASE WHEN stocked_on < ? THEN list_price ELSE 0 END), 0) AS aging_value, '
                .'MIN(stocked_on) AS oldest',
                [$cutoff, $cutoff],
            )
            ->first();

        // Current action status across aging vehicles (latest action per vehicle).
        $byStatus = $this->filtered($dealershipId, $f)
            ->whereDate('stocked_on', '<', $cutoff)
            ->with('currentAction')
            ->get(['id'])
            ->countBy(fn (Vehicle $v) => $v->currentAction?->status->value ?? VehicleFilter::NO_ACTION)
            ->all();

        $oldest = $row->oldest ? Aging::daysInStock(CarbonImmutable::parse($row->oldest), $today) : null;

        return [
            'dealership_id' => $dealershipId,
            'as_of' => $today->toDateString(),
            'aging_threshold_days' => $this->threshold,
            'total_vehicles' => (int) $row->total,
            'total_stock_value' => (int) $row->total_value,
            'aging_vehicles' => (int) $row->aging,
            'aging_stock_value' => (int) $row->aging_value,
            'aging_without_action' => (int) ($byStatus[VehicleFilter::NO_ACTION] ?? 0),
            'oldest_days_in_stock' => $oldest,
            'actions_by_status' => (object) $byStatus,
        ];
    }

    // -- commands -----------------------------------------------------------------

    /**
     * Log an action for an aging vehicle.
     *
     * @return array{0: VehicleAction, 1: bool} the action, and whether it was newly created
     *                                          (false when an Idempotency-Key is replayed)
     */
    public function logAction(
        User $user,
        int $dealershipId,
        int $vehicleId,
        ActionStatus $status,
        ?string $note,
        ?string $idempotencyKey,
    ): array {
        $vehicle = $this->requireVehicle($user, $dealershipId, $vehicleId);
        $note = ($note === null || trim($note) === '') ? null : trim($note);

        // A replay returns the original result even if the vehicle has since changed
        // (sold, say): the client is asking "did my earlier request succeed?".
        if ($idempotencyKey !== null) {
            $existing = $this->findByKey($vehicle->id, $idempotencyKey);
            if ($existing) {
                return [$this->replay($existing, $status, $note, $idempotencyKey), false];
            }
        }

        $today = Clock::today();
        if ($vehicle->status === VehicleStatus::Sold) {
            throw ApiProblem::conflict("Vehicle {$vehicleId} is sold; actions can no longer be logged.");
        }
        if (! Aging::isAging($vehicle->stocked_on, $today, $this->threshold)) {
            $days = Aging::daysInStock($vehicle->stocked_on, $today);
            throw ApiProblem::conflict(
                "Vehicle {$vehicleId} has been in stock {$days} days; actions can only be logged "
                ."for aging stock (> {$this->threshold} days)."
            );
        }

        try {
            $action = VehicleAction::create([
                'vehicle_id' => $vehicle->id,
                'status' => $status,
                'note' => $note,
                'created_by' => $user->email,
                'created_at' => Clock::now(),
                'days_in_stock_at_action' => Aging::daysInStock($vehicle->stocked_on, $today),
                'idempotency_key' => $idempotencyKey,
            ]);
        } catch (UniqueConstraintViolationException $e) {
            // Lost a race with an identical concurrent request carrying the same key.
            $existing = $idempotencyKey !== null ? $this->findByKey($vehicle->id, $idempotencyKey) : null;
            if ($existing === null) {
                throw $e;
            }

            return [$this->replay($existing, $status, $note, $idempotencyKey), false];
        }

        Log::info('vehicle action logged', [
            'dealership_id' => $dealershipId,
            'vehicle_id' => $vehicle->id,
            'action_status' => $status->value,
            'action_id' => $action->id,
            'user_id' => $user->id,
        ]);

        app(Metrics::class)->increment('inventory_actions_logged_total', ['status' => $status->value]);

        return [$action, true];
    }

    protected function findByKey(int $vehicleId, string $key): ?VehicleAction
    {
        // Always ask the primary: a key written a moment ago must be found even if reads
        // normally go to the replica.
        return VehicleAction::query()->useWritePdo()->where('vehicle_id', $vehicleId)->where('idempotency_key', $key)->first();
    }

    private function replay(VehicleAction $existing, ActionStatus $status, ?string $note, string $key): VehicleAction
    {
        if ($existing->status !== $status || $existing->note !== $note) {
            throw ApiProblem::idempotencyMismatch(
                "Idempotency-Key '{$key}' was already used for a different action on this vehicle. "
                .'Use a new key for a new action.'
            );
        }
        Log::info('idempotent replay', ['action_id' => $existing->id]);

        return $existing;
    }
}
