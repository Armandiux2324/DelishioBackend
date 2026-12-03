<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Promotion\PromotionRequest;
use App\Http\Resources\PromotionResource;
use App\Models\Promotion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PromotionController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return PromotionResource::collection(Promotion::with(['menuItems', 'categories'])->orderBy('name')->orderBy('id')->paginate(20));
    }

    public function store(PromotionRequest $request): JsonResponse
    {
        return (new PromotionResource($this->persist($request)))->response()->setStatusCode(201);
    }

    public function show(Promotion $promotion): PromotionResource
    {
        return new PromotionResource($promotion->load(['menuItems', 'categories']));
    }

    public function update(PromotionRequest $request, Promotion $promotion): PromotionResource
    {
        return new PromotionResource($this->persist($request, $promotion));
    }

    public function destroy(Promotion $promotion): Response
    {
        DB::transaction(fn () => Promotion::whereKey($promotion->id)->lockForUpdate()->firstOrFail()->delete());

        return response()->noContent();
    }

    private function persist(PromotionRequest $request, ?Promotion $existing = null): Promotion
    {
        $path = null;
        $previousPath = null;
        try {
            $promotion = DB::transaction(function () use ($request, $existing, &$path, &$previousPath) {
                $promotion = $existing ? Promotion::whereKey($existing->id)->lockForUpdate()->firstOrFail() : new Promotion;
                if ($existing) {
                    $request->validateState($promotion, $request->validated());
                }
                $previousPath = $promotion->image_path;
                $promotion->fill($request->safe()->except(['image', 'menu_item_ids', 'category_ids']));
                if ($promotion->condition_type === 'category_discount') {
                    $promotion->condition_value = null;
                }
                $promotion->save();
                if ($request->hasFile('image')) {
                    $path = $request->file('image')->store('promotions/'.$promotion->restaurant_id.'/'.$promotion->id, 'public');
                    if ($path === false) {
                        throw new \RuntimeException('Unable to store promotion image.');
                    }
                    $promotion->forceFill(['image_path' => $path])->save();
                }
                $this->syncTargets($promotion, $request->validated());

                return $promotion->refresh()->load(['menuItems', 'categories']);
            });
        } catch (Throwable $exception) {
            if (is_string($path)) {
                Storage::disk('public')->delete($path);
            }
            throw $exception;
        }
        if (is_string($path) && is_string($previousPath)) {
            DB::afterCommit(fn () => Storage::disk('public')->delete($previousPath));
        }

        return $promotion;
    }

    private function syncTargets(Promotion $promotion, array $data): void
    {
        if (array_key_exists('menu_item_ids', $data)) {
            $promotion->menuItems()->sync(collect($data['menu_item_ids'])->sort()->values()->all());
        }
        if (array_key_exists('category_ids', $data)) {
            $promotion->categories()->sync(collect($data['category_ids'])->sort()->values()->all());
        }
    }
}
