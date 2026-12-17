<?php

namespace App\Http\Controllers\Api;

use App\Enums\ActionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreActionRequest;
use App\Http\Requests\VehicleIndexRequest;
use App\Http\Resources\ActionResource;
use App\Http\Resources\VehicleResource;
use App\Services\InventoryService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    public function __construct(private readonly InventoryService $inventory) {}

    public function dealerships(Request $request): JsonResponse
    {
        return response()->json(
            $this->inventory->dealershipsFor($request->user())->map->only(['id', 'name'])->values()
        );
    }

    public function vehicles(VehicleIndexRequest $request, int $dealership): JsonResponse
    {
        return $this->page($this->inventory->search(
            $request->user(), $dealership, $request->filter(), $request->page(), $request->pageSize()
        ));
    }

    public function agingStock(VehicleIndexRequest $request, int $dealership): JsonResponse
    {
        return $this->page($this->inventory->search(
            $request->user(), $dealership, $request->filter(agingOnly: true), $request->page(), $request->pageSize()
        ));
    }

    /** Accepts the same filters as the vehicle list, so the tiles match the filtered list. */
    public function summary(VehicleIndexRequest $request, int $dealership): JsonResponse
    {
        return response()->json($this->inventory->summary($request->user(), $dealership, $request->filter()));
    }

    public function facets(Request $request, int $dealership): JsonResponse
    {
        return response()->json($this->inventory->facets($request->user(), $dealership));
    }

    public function vehicle(Request $request, int $dealership, int $vehicle): VehicleResource
    {
        $v = $this->inventory->requireVehicle($request->user(), $dealership, $vehicle);

        return new VehicleResource($v->load('currentAction'));
    }

    public function actions(Request $request, int $dealership, int $vehicle): JsonResponse
    {
        $v = $this->inventory->requireVehicle($request->user(), $dealership, $vehicle);

        return response()->json(ActionResource::collection($v->actions()->get()));
    }

    public function storeAction(StoreActionRequest $request, int $dealership, int $vehicle): JsonResponse
    {
        [$action, $created] = $this->inventory->logAction(
            $request->user(),
            $dealership,
            $vehicle,
            ActionStatus::from($request->input('status')),
            $request->input('note'),
            $request->header('Idempotency-Key'),
        );

        $response = response()->json(new ActionResource($action), $created ? 201 : 200);

        return $created ? $response : $response->header('Idempotent-Replayed', 'true');
    }

    private function page(LengthAwarePaginator $p): JsonResponse
    {
        return response()->json([
            'items' => VehicleResource::collection($p->items()),
            'total' => $p->total(),
            'page' => $p->currentPage(),
            'page_size' => $p->perPage(),
            'aging_threshold_days' => $this->inventory->threshold(),
        ]);
    }
}
