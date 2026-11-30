<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductAddonGroup;
use App\Models\ProductAddonPrice;
use App\Helpers\VietnameseSlug;
use App\Services\ProductCatalogCache;
use App\Services\SlugHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    /**
     * List products with filters
     */
    public function index(Request $request)
    {
        // Don't cache admin queries
        if ($request->filled('show_all') || $request->filled('search')) {
            return response()->json($this->getProductsData($request));
        }

        $cacheKey = ProductCatalogCache::listKey($request->all());

        $products = Cache::remember($cacheKey, 3600, function() use ($request) {
            return $this->getProductsData($request);
        });

        return response()->json($products);
    }

    private function getProductsData(Request $request)
    {
        $query = Product::with('category');

        // Filters
        if ($request->filled('category_id')) {
            $catId = $request->category_id;
            $query->where(function($q) use ($catId) {
                $q->where('category_id', $catId)
                  ->orWhereHas('categories', fn($r) => $r->where('categories.id', $catId));
            });
        } elseif ($request->filled('category_slug')) {
            $cat = \App\Models\Category::where('slug', $request->category_slug)->first();
            if ($cat) {
                $catId = $cat->id;
                $query->where(function($q) use ($catId) {
                    $q->where('category_id', $catId)
                      ->orWhereHas('categories', fn($r) => $r->where('categories.id', $catId));
                });
            }
        }
        if ($request->filled('gender')) {
            $query->filterByGender($request->gender);
        }
        if ($request->filled('color')) {
            $query->filterByColor($request->color);
        }
        if ($request->filled('face_shape')) {
            $query->filterByFaceShape($request->face_shape);
        }
        if ($request->filled('frame_style')) {
            $query->filterByFrameStyle($request->frame_style);
        }
        if ($request->filled('material')) {
            $query->filterByMaterial($request->material);
        }
        if ($request->filled('price_min') || $request->filled('price_max')) {
            $query->filterByPrice($request->price_min, $request->price_max);
        }
        if ($request->filled('is_featured') || $request->filled('featured')) {
            $query->featured()->orderBy('featured_order', 'asc')->orderBy('id', 'asc');
        }
        if ($request->filled('is_new')) {
            $query->where('is_new', true);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%")
                  ->orWhere('sku', 'like', "%{$search}%");
            });
        }

        // Active filter (default: only active for public)
        if (!$request->filled('show_all')) {
            $query->active();
        }

        // Sorting
        $sort = $request->get('sort', 'newest');
        switch ($sort) {
            case 'price-asc':
                $query->orderByRaw('COALESCE(NULLIF(sale_price, 0), price) ASC');
                break;
            case 'price-desc':
                $query->orderByRaw('COALESCE(NULLIF(sale_price, 0), price) DESC');
                break;
            case 'popular':
                $query->orderBy('views', 'desc');
                break;
            case 'bestselling':
                $query->orderBy('sold', 'desc');
                break;
            case 'newest':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $perPage = $request->get('per_page', 12);
        return $query->paginate($perPage)->toArray();
    }

    /**
     * Show single product by slug or ID
     */
    public function show(Request $request, string $slugOrId)
    {
        $isAdmin = auth('sanctum')->check();

        if (! $isAdmin) {
            $redirect = SlugHistory::publicRedirect('product', $slugOrId, $request, '/san-pham');
            if ($redirect) {
                return $redirect;
            }
        }

        if ($isAdmin) {
            $productData = $this->getProductDetailData($slugOrId, true);
        } else {
            $cacheKey = ProductCatalogCache::showKey($slugOrId);
            $productData = Cache::remember($cacheKey, 3600, function() use ($slugOrId) {
                return $this->getProductDetailData($slugOrId, false);
            });

            // A cache entry may have been written before the product was
            // deactivated. Never expose that stale payload to public callers.
            if ($productData && !($productData['is_active'] ?? false)) {
                Cache::forget($cacheKey);
                $productData = null;
            }
        }

        if (!$productData) {
            abort(404);
        }

        // Increment views safely without blocking (only for public requests)
        if (!$isAdmin) {
            try {
                // toBase(): bump the counter without touching updated_at (used as lastmod).
                Product::where('id', $productData['id'])->toBase()->increment('views');
            } catch (\Exception $e) {
                // Ignore view increment errors
            }
        }

        return response()->json($productData);
    }

    /**
     * Public: Get products related to a product's categories.
     *
     * Related products must share one of the current product's primary or
     * secondary categories. Products without categories fall back to the
     * current product's brand/JSON attributes instead of returning arbitrary
     * newest products.
     */
    public function related(Request $request, string $slugOrId)
    {
        $product = Product::with('categories')
            ->active()
            ->where(function ($query) use ($slugOrId) {
                $query->where('slug', $slugOrId)
                    ->orWhere('id', is_numeric($slugOrId) ? $slugOrId : 0);
            })
            ->firstOrFail();

        $perPage = min(max((int) $request->get('per_page', 10), 1), 24);
        $categoryIds = collect([$product->category_id])
            ->merge($product->categories->pluck('id'))
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        $query = Product::with(['category', 'categories'])
            ->active()
            ->where('products.id', '<>', $product->id);

        if ($categoryIds->isNotEmpty()) {
            $query->where(function ($categoryQuery) use ($categoryIds) {
                $categoryQuery->whereIn('products.category_id', $categoryIds->all())
                    ->orWhereHas('categories', function ($pivotQuery) use ($categoryIds) {
                        $pivotQuery->whereIn('categories.id', $categoryIds->all());
                    });
            });
        } else {
            $query->where(function ($similarityQuery) use ($product) {
                $hasSimilarityRule = false;

                if (filled($product->brand)) {
                    $similarityQuery->where('brand', $product->brand);
                    $hasSimilarityRule = true;
                }

                foreach (['gender', 'face_shapes', 'frame_styles', 'materials'] as $attribute) {
                    $values = $product->{$attribute};
                    $values = is_array($values) ? $values : (filled($values) ? [$values] : []);
                    $values = array_values(array_filter($values, 'is_scalar'));

                    if (empty($values)) {
                        continue;
                    }

                    $similarityQuery->orWhere(function ($attributeQuery) use ($attribute, $values) {
                        foreach ($values as $value) {
                            $attributeQuery->orWhereJsonContains($attribute, $value);
                        }
                    });
                    $hasSimilarityRule = true;
                }

                if (!$hasSimilarityRule) {
                    $similarityQuery->whereRaw('1 = 0');
                }
            });
        }

        // Rank the category-matched pool by several product signals instead
        // of returning the newest products in the category.
        $products = $query
            ->get()
            ->map(function (Product $candidate) use ($product): array {
                return [
                    'product' => $candidate,
                    'score' => $this->relatedProductScore($product, $candidate),
                ];
            })
            ->sort(function (array $left, array $right): int {
                $scoreComparison = ($right['score'] ?? 0) <=> ($left['score'] ?? 0);
                if ($scoreComparison !== 0) {
                    return $scoreComparison;
                }

                $leftProduct = $left['product'];
                $rightProduct = $right['product'];
                $featuredComparison = (int) $rightProduct->is_featured <=> (int) $leftProduct->is_featured;
                if ($featuredComparison !== 0) {
                    return $featuredComparison;
                }

                $soldComparison = (int) $rightProduct->sold <=> (int) $leftProduct->sold;
                if ($soldComparison !== 0) {
                    return $soldComparison;
                }

                $createdComparison = strcmp(
                    (string) ($rightProduct->created_at ?? ''),
                    (string) ($leftProduct->created_at ?? '')
                );
                if ($createdComparison !== 0) {
                    return $createdComparison;
                }

                return (int) $leftProduct->id <=> (int) $rightProduct->id;
            })
            ->take($perPage)
            ->pluck('product')
            ->values();

        return response()->json([
            'data' => $products,
            'meta' => [
                'total' => $products->count(),
                'per_page' => $perPage,
            ],
        ]);
    }

    /**
     * Score related products using catalogue meaning, not just recency.
     * Category overlap remains the strongest signal; the other signals make
     * products within the same category useful and varied.
     */
    private function relatedProductScore(Product $source, Product $candidate): int
    {
        $sourceCategoryIds = $this->relatedProductCategoryIds($source);
        $candidateCategoryIds = $this->relatedProductCategoryIds($candidate);
        $sharedCategoryCount = count(array_intersect($sourceCategoryIds, $candidateCategoryIds));

        $score = $sharedCategoryCount * 100;
        if ($source->category_id && (int) $source->category_id === (int) $candidate->category_id) {
            $score += 35;
        }

        if ($this->normalizeRelatedValue($source->brand) !== ''
            && $this->normalizeRelatedValue($source->brand) === $this->normalizeRelatedValue($candidate->brand)) {
            $score += 30;
        }

        foreach ([
            'frame_styles' => 22,
            'materials' => 18,
            'face_shapes' => 14,
            'gender' => 10,
            'colors' => 6,
        ] as $attribute => $weight) {
            $sourceValues = $this->relatedProductAttributeValues($source, $attribute);
            $candidateValues = $this->relatedProductAttributeValues($candidate, $attribute);
            $sharedValues = count(array_intersect($sourceValues, $candidateValues));
            $score += min($sharedValues, 2) * $weight;
        }

        $sourcePrice = (float) ($source->sale_price ?: $source->price);
        $candidatePrice = (float) ($candidate->sale_price ?: $candidate->price);
        if ($sourcePrice > 0 && $candidatePrice > 0) {
            $priceRatio = min($sourcePrice, $candidatePrice) / max($sourcePrice, $candidatePrice);
            $score += $priceRatio >= 0.85 ? 12 : ($priceRatio >= 0.65 ? 6 : 0);
        }

        return $score;
    }

    private function relatedProductCategoryIds(Product $product): array
    {
        $categoryIds = collect([(int) $product->category_id]);
        if ($product->relationLoaded('categories')) {
            $categoryIds = $categoryIds->merge($product->categories->pluck('id'));
        }

        return $categoryIds
            ->filter(fn ($id) => (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function relatedProductAttributeValues(Product $product, string $attribute): array
    {
        $values = $product->{$attribute};
        $values = is_array($values) ? $values : (filled($values) ? [$values] : []);

        return array_values(array_unique(array_filter(array_map(
            fn ($value) => $this->normalizeRelatedValue($value),
            $values
        ))));
    }

    private function normalizeRelatedValue(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Str::ascii(mb_strtolower(trim((string) $value)))));
    }

    /**
     * Get raw product detail data without caching
     */
    private function getProductDetailData(string $slugOrId, bool $includeInactive = false)
    {
        $query = Product::with(['category', 'categories', 'faqs' => function($q) {
            $q->where('is_active', true)->orderBy('order', 'asc');
        }])
            ->where(function ($query) use ($slugOrId) {
                $query->where('slug', $slugOrId)
                    ->orWhere('id', is_numeric($slugOrId) ? $slugOrId : 0);
            });

        if (!$includeInactive) {
            $query->active();
        }

        $product = $query->first();

        if (!$product) {
            return null;
        }

        // Load relations independently and safely (tables may not be migrated yet)
        try {
            $product->load(['addonGroups.options']);
        } catch (\Exception $e) {
            \Log::warning("Could not load product addonGroups: " . $e->getMessage());
            $product->setRelation('addonGroups', collect([]));
        }

        try {
            $product->load(['addonPrices']);
        } catch (\Exception $e) {
            \Log::warning("Could not load product addonPrices: " . $e->getMessage());
            $product->setRelation('addonPrices', collect([]));
        }

        try {
            $product->load(['collections']);
        } catch (\Exception $e) {
            \Log::warning("Could not load product collections: " . $e->getMessage());
            $product->setRelation('collections', collect([]));
        }

        $constraints = [];
        try {
            $optionIds = $product->addonGroups->pluck('options')->flatten()->pluck('id')->toArray();
            if (!empty($optionIds)) {
                // Check if product has its own constraints
                $perProduct = \App\Models\AddonOptionConstraint::where('product_id', $product->id)
                    ->where(function ($q) use ($optionIds) {
                        $q->whereIn('option_id', $optionIds)
                          ->orWhereIn('blocked_option_id', $optionIds);
                    })
                    ->get();

                if ($perProduct->isNotEmpty()) {
                    // Use per-product constraints
                    $constraints = $perProduct->map(fn($c) => [
                        'option_id' => $c->option_id,
                        'blocked_option_id' => $c->blocked_option_id,
                    ])->values()->toArray();
                } else {
                    // Fallback to global constraints
                    $constraints = \App\Models\AddonOptionConstraint::whereNull('product_id')
                        ->where(function ($q) use ($optionIds) {
                            $q->whereIn('option_id', $optionIds)
                              ->orWhereIn('blocked_option_id', $optionIds);
                        })
                        ->get()
                        ->map(fn($c) => [
                            'option_id' => $c->option_id,
                            'blocked_option_id' => $c->blocked_option_id,
                        ])
                        ->values()
                        ->toArray();
                }
            }
        } catch (\Exception $e) {
            \Log::warning("Could not load product addon constraints: " . $e->getMessage());
        }

        $data = $product->toArray();
        $data['addon_constraints'] = $constraints;
        return $data;
    }

    /**
     * Store new product
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'content' => 'nullable|string',
            'price' => 'required|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0',
            'images' => 'nullable|array',
            'thumbnail' => 'nullable|string',
            'thumbnail_alt' => 'nullable|string|max:255',
            'thumbnail_caption' => 'nullable|string|max:1000',
            'image_alts' => 'nullable|array',
            'image_alts.*' => 'nullable|string|max:255',
            'image_captions' => 'nullable|array',
            'image_captions.*' => 'nullable|string|max:1000',
            'colors' => 'nullable|array',
            'color_names' => 'nullable|array',
            'color_variants' => 'nullable|array',
            'color_variants.*.color' => 'required|string|max:50',
            'color_variants.*.color_name' => 'required|string|max:100',
            'color_variants.*.images' => 'nullable|array',
            'color_variants.*.images.*' => 'string|max:2048',
            'prescription' => 'nullable|array',
            'gender' => 'nullable|array',
            'face_shapes' => 'nullable|array',
            'frame_styles' => 'nullable|array',
            'materials' => 'nullable|array',
            'brand' => 'nullable|string',
            'sku' => 'nullable|string|unique:products',
            'category_id' => 'nullable|exists:categories,id',
            'meta_title' => 'nullable|string',
            'meta_desc' => 'nullable|string',
            'meta_keywords' => 'nullable|string',
            'og_image' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'is_featured' => 'nullable|boolean',
            'is_new' => 'nullable|boolean',
            'featured_order' => 'nullable|integer|min:0',
            'stock' => 'nullable|integer|min:0',
            'weight' => 'nullable|string',
            'frame_width' => 'nullable|string',
            'lens_width' => 'nullable|string',
            'lens_height' => 'nullable|string',
            'bridge_width' => 'nullable|string',
            'temple_length' => 'nullable|string',
        ]);

        $data['color_variants'] = $this->normalizeColorVariants(
            $data['color_variants'] ?? [],
            $data['colors'] ?? []
        );

        // Generate slug
        $data['slug'] = VietnameseSlug::make($data['name']);

        if (! empty($data['thumbnail']) && empty(trim((string) ($data['thumbnail_alt'] ?? '')))) {
            $data['thumbnail_alt'] = $data['name'];
        }

        // Ensure unique slug
        $existingSlug = Product::where('slug', $data['slug'])->exists();
        if ($existingSlug) {
            $data['slug'] .= '-' . time();
        }

        $product = Product::create($data);

        if ($request->has('faqs') && is_array($request->faqs)) {
            foreach ($request->faqs as $i => $faqData) {
                if (!empty($faqData['question']) && !empty($faqData['answer'])) {
                    $product->faqs()->create([
                        'question' => $faqData['question'],
                        'answer' => $faqData['answer'],
                        'order' => $i,
                        'is_active' => $faqData['is_active'] ?? true,
                    ]);
                }
            }
        }

        // Handle addon groups + prices
        if ($request->has('addon_groups') && is_array($request->addon_groups)) {
            $this->syncAddonGroups($product, $request->addon_groups);
        }
        if ($request->has('addon_prices') && is_array($request->addon_prices)) {
            $this->syncAddonPrices($product, $request->addon_prices);
        }

        // Handle collections
        if ($request->has('collection_ids') && is_array($request->collection_ids)) {
            $syncData = [];
            foreach ($request->collection_ids as $i => $cid) {
                $syncData[$cid] = ['order' => $i];
            }
            $product->collections()->sync($syncData);
        }

        // Handle categories (multi-select)
        if ($request->has('category_ids') && is_array($request->category_ids)) {
            $product->categories()->sync($request->category_ids);
            // Keep primary category_id in sync (first selected)
            if (!empty($request->category_ids)) {
                $product->update(['category_id' => $request->category_ids[0]]);
            }
        }

        ProductCatalogCache::bump();

        return response()->json($product->load(['faqs', 'addonGroups.options', 'addonPrices', 'collections', 'categories']), 201);
    }

    /**
     * Update product
     */
    public function update(Request $request, Product $product)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'nullable|string',
            'content' => 'nullable|string',
            'price' => 'sometimes|numeric|min:0',
            'sale_price' => 'nullable|numeric|min:0',
            'images' => 'nullable|array',
            'thumbnail' => 'nullable|string',
            'thumbnail_alt' => 'nullable|string|max:255',
            'thumbnail_caption' => 'nullable|string|max:1000',
            'image_alts' => 'nullable|array',
            'image_alts.*' => 'nullable|string|max:255',
            'image_captions' => 'nullable|array',
            'image_captions.*' => 'nullable|string|max:1000',
            'colors' => 'nullable|array',
            'color_names' => 'nullable|array',
            'color_variants' => 'nullable|array',
            'color_variants.*.color' => 'required|string|max:50',
            'color_variants.*.color_name' => 'required|string|max:100',
            'color_variants.*.images' => 'nullable|array',
            'color_variants.*.images.*' => 'string|max:2048',
            'prescription' => 'nullable|array',
            'gender' => 'nullable|array',
            'face_shapes' => 'nullable|array',
            'frame_styles' => 'nullable|array',
            'materials' => 'nullable|array',
            'brand' => 'nullable|string',
            'sku' => 'nullable|string|unique:products,sku,' . $product->id,
            'category_id' => 'nullable|exists:categories,id',
            'meta_title' => 'nullable|string',
            'meta_desc' => 'nullable|string',
            'meta_keywords' => 'nullable|string',
            'og_image' => 'nullable|string',
            'is_active' => 'nullable|boolean',
            'is_featured' => 'nullable|boolean',
            'is_new' => 'nullable|boolean',
            'regenerate_slug' => 'sometimes|boolean',
            'requested_slug' => [
                Rule::requiredIf(fn () => $request->boolean('regenerate_slug')),
                'string',
                'max:255',
            ],
            'featured_order' => 'nullable|integer|min:0',
            'stock' => 'nullable|integer|min:0',
            'weight' => 'nullable|string',
            'frame_width' => 'nullable|string',
            'lens_width' => 'nullable|string',
            'lens_height' => 'nullable|string',
            'bridge_width' => 'nullable|string',
            'temple_length' => 'nullable|string',
        ]);

        if (array_key_exists('color_variants', $data) || array_key_exists('colors', $data)) {
            $data['color_variants'] = $this->normalizeColorVariants(
                $data['color_variants'] ?? ($product->color_variants ?? []),
                $data['colors'] ?? ($product->colors ?? [])
            );
        }

        $resultingThumbnail = $data['thumbnail'] ?? $product->thumbnail;
        $resultingAlt = array_key_exists('thumbnail_alt', $data)
            ? $data['thumbnail_alt']
            : $product->thumbnail_alt;
        if (! empty($resultingThumbnail) && empty(trim((string) $resultingAlt))) {
            $data['thumbnail_alt'] = $data['name'] ?? $product->name;
        }

        // A normal edit must never change an existing public URL. Slug
        // regeneration is an explicit, confirmed admin action only.
        $regenerateSlug = (bool) ($data['regenerate_slug'] ?? false);
        $requestedSlug = $data['requested_slug'] ?? null;
        unset($data['regenerate_slug']);
        unset($data['requested_slug']);

        $product = DB::transaction(function () use (
            &$product,
            $data,
            $regenerateSlug,
            $requestedSlug,
            $request
        ) {
            if ($regenerateSlug) {
                $newSlug = VietnameseSlug::make($data['name'] ?? $product->name);
                if ($requestedSlug !== $newSlug) {
                    throw ValidationException::withMessages([
                        'slug' => 'Slug xem trước đã cũ. Vui lòng tạo và xác nhận lại slug.',
                    ]);
                }

                if ($newSlug !== $product->slug) {
                    $product = SlugHistory::change($product, SlugHistory::PRODUCT, $newSlug);
                    $data['slug'] = $newSlug;
                }
            }

            $product->update($data);

            if ($request->has('faqs') && is_array($request->faqs)) {
                $product->faqs()->delete();
                foreach ($request->faqs as $i => $faqData) {
                    if (!empty($faqData['question']) && !empty($faqData['answer'])) {
                        $product->faqs()->create([
                            'question' => $faqData['question'],
                            'answer' => $faqData['answer'],
                            'order' => $i,
                            'is_active' => $faqData['is_active'] ?? true,
                        ]);
                    }
                }
            }

            // Handle addon groups + prices
            if ($request->has('addon_groups') && is_array($request->addon_groups)) {
                $this->syncAddonGroups($product, $request->addon_groups);
            }
            if ($request->has('addon_prices') && is_array($request->addon_prices)) {
                $this->syncAddonPrices($product, $request->addon_prices);
            }

            // Handle collections
            if ($request->has('collection_ids') && is_array($request->collection_ids)) {
                $syncData = [];
                foreach ($request->collection_ids as $i => $cid) {
                    $syncData[$cid] = ['order' => $i];
                }
                $product->collections()->sync($syncData);
            }

            // Handle categories (multi-select)
            if ($request->has('category_ids') && is_array($request->category_ids)) {
                $product->categories()->sync($request->category_ids);
                if (!empty($request->category_ids)) {
                    $product->update(['category_id' => $request->category_ids[0]]);
                }
            }

            return $product;
        });

        ProductCatalogCache::bump();

        return response()->json($product->load(['faqs', 'addonGroups.options', 'addonPrices', 'collections', 'categories']));
    }

    private function normalizeColorVariants(array $variants, array $colors): array
    {
        $allowedColors = array_fill_keys(array_map('strval', $colors), true);
        $normalized = [];

        foreach ($variants as $variant) {
            if (!is_array($variant)) continue;

            $color = trim((string) ($variant['color'] ?? ''));
            if ($color === '' || !isset($allowedColors[$color]) || isset($normalized[$color])) continue;

            $images = array_values(array_unique(array_filter(
                array_map(fn ($image) => trim((string) $image), (array) ($variant['images'] ?? []))
            )));

            $normalized[$color] = [
                'color' => $color,
                'color_name' => trim((string) ($variant['color_name'] ?? $color)),
                'images' => $images,
            ];
        }

        return array_values($normalized);
    }

    /**
     * Delete product
     */
    public function destroy(Product $product)
    {
        $product->delete();
        ProductCatalogCache::bump();
        return response()->json(['message' => 'Xóa sản phẩm thành công']);
    }

    /**
     * Save per-product addon constraints
     * Expected: { constraints: [{ option_id: 1, blocked_option_id: 5 }, ...] }
     */
    public function saveConstraints(Request $request, Product $product)
    {
        $data = $request->validate([
            'constraints' => 'present|array',
            'constraints.*.option_id' => 'required|integer',
            'constraints.*.blocked_option_id' => 'required|integer',
        ]);

        try {
            // Remove existing per-product constraints
            \App\Models\AddonOptionConstraint::where('product_id', $product->id)->delete();

            // Insert new ones
            foreach ($data['constraints'] as $c) {
                if ($c['option_id'] == $c['blocked_option_id']) continue;

                \App\Models\AddonOptionConstraint::create([
                    'product_id' => $product->id,
                    'option_id' => $c['option_id'],
                    'blocked_option_id' => $c['blocked_option_id'],
                ]);
            }

            ProductCatalogCache::bump();
            return response()->json(['message' => 'Đã lưu ràng buộc cho sản phẩm']);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Export products to CSV (Excel-compatible)
     */
    public function exportExcel(Request $request)
    {
        $query = Product::with('category')->orderBy('id', 'asc');

        // Filter by category if provided
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->is_active === 'true' || $request->is_active === '1');
        }

        $products = $query->get();

        $headers = [
            'ID', 'SKU', 'Tên sản phẩm', 'Slug', 'Danh mục', 'Thương hiệu',
            'Giá gốc', 'Giá khuyến mãi', 'Tồn kho', 'Đã bán', 'Lượt xem',
            'Giới tính', 'Màu sắc', 'Tên màu',
            'Chất liệu', 'Kiểu gọng', 'Khuôn mặt',
            'Cân nặng', 'Chiều rộng gọng', 'Chiều rộng tròng', 'Chiều cao tròng',
            'Chiều rộng cầu', 'Chiều dài càng',
            'Mô tả ngắn', 'Ảnh đại diện', 'Ảnh chi tiết',
            'Hoạt động', 'Nổi bật', 'Mới',
            'Meta Title', 'Meta Desc', 'Meta Keywords', 'Color Variants JSON',
            'Ngày tạo',
        ];

        $callback = function () use ($products, $headers) {
            $file = fopen('php://output', 'w');

            // UTF-8 BOM for Excel
            fwrite($file, "\xEF\xBB\xBF");

            // Header row
            fputcsv($file, $headers);

            foreach ($products as $p) {
                fputcsv($file, [
                    $p->id,
                    $p->sku ?? '',
                    $p->name,
                    $p->slug,
                    $p->category?->name ?? '',
                    $p->brand ?? '',
                    $p->price,
                    $p->sale_price ?? '',
                    $p->stock ?? 0,
                    $p->sold ?? 0,
                    $p->views ?? 0,
                    $p->gender ?? '',
                    is_array($p->colors) ? implode('|', $p->colors) : '',
                    is_array($p->color_names) ? implode('|', $p->color_names) : '',
                    is_array($p->materials) ? implode('|', $p->materials) : '',
                    is_array($p->frame_styles) ? implode('|', $p->frame_styles) : '',
                    is_array($p->face_shapes) ? implode('|', $p->face_shapes) : '',
                    $p->weight ?? '',
                    $p->frame_width ?? '',
                    $p->lens_width ?? '',
                    $p->lens_height ?? '',
                    $p->bridge_width ?? '',
                    $p->temple_length ?? '',
                    $p->description ?? '',
                    $p->thumbnail ?? '',
                    is_array($p->images) ? implode('|', $p->images) : '',
                    $p->is_active ? '1' : '0',
                    $p->is_featured ? '1' : '0',
                    $p->is_new ? '1' : '0',
                    $p->meta_title ?? '',
                    $p->meta_desc ?? '',
                    $p->meta_keywords ?? '',
                    !empty($p->color_variants) ? json_encode($p->color_variants, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '',
                    $p->created_at?->format('Y-m-d H:i:s') ?? '',
                ]);
            }

            fclose($file);
        };

        $filename = 'san-pham-' . date('Y-m-d-His') . '.csv';

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * Import products from CSV
     */
    public function importExcel(Request $request)
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt,xlsx|max:10240',
            'mode' => 'nullable|string|in:create,update,upsert',
        ]);

        $mode = $request->get('mode', 'upsert'); // upsert = tạo mới hoặc cập nhật theo SKU
        $file = $request->file('file');

        // Read CSV
        $handle = fopen($file->getRealPath(), 'r');
        if (!$handle) {
            return response()->json(['error' => 'Không thể đọc file'], 400);
        }

        // Remove BOM if present
        $bom = fread($handle, 3);
        if ($bom !== "\xEF\xBB\xBF") {
            rewind($handle);
        }

        // Read header
        $headerRow = fgetcsv($handle);
        if (!$headerRow || count($headerRow) < 3) {
            fclose($handle);
            return response()->json(['error' => 'File CSV không hợp lệ hoặc thiếu header'], 400);
        }

        // Map header names to column indices
        $headerMap = [];
        $expectedHeaders = [
            'ID' => 'id', 'SKU' => 'sku', 'Tên sản phẩm' => 'name', 'Slug' => 'slug',
            'Danh mục' => 'category_name', 'Thương hiệu' => 'brand',
            'Giá gốc' => 'price', 'Giá khuyến mãi' => 'sale_price',
            'Tồn kho' => 'stock', 'Đã bán' => 'sold', 'Lượt xem' => 'views',
            'Giới tính' => 'gender', 'Màu sắc' => 'colors', 'Tên màu' => 'color_names',
            'Chất liệu' => 'materials', 'Kiểu gọng' => 'frame_styles', 'Khuôn mặt' => 'face_shapes',
            'Cân nặng' => 'weight', 'Chiều rộng gọng' => 'frame_width',
            'Chiều rộng tròng' => 'lens_width', 'Chiều cao tròng' => 'lens_height',
            'Chiều rộng cầu' => 'bridge_width', 'Chiều dài càng' => 'temple_length',
            'Mô tả ngắn' => 'description', 'Ảnh đại diện' => 'thumbnail', 'Ảnh chi tiết' => 'images',
            'Hoạt động' => 'is_active', 'Nổi bật' => 'is_featured', 'Mới' => 'is_new',
            'Meta Title' => 'meta_title', 'Meta Desc' => 'meta_desc', 'Meta Keywords' => 'meta_keywords',
            'Color Variants JSON' => 'color_variants',
        ];

        foreach ($headerRow as $index => $header) {
            $header = trim($header);
            if (isset($expectedHeaders[$header])) {
                $headerMap[$expectedHeaders[$header]] = $index;
            }
        }

        if (!isset($headerMap['name'])) {
            fclose($handle);
            return response()->json(['error' => 'File thiếu cột "Tên sản phẩm"'], 400);
        }

        // Cache categories
        $categories = \App\Models\Category::all()->keyBy(function ($c) {
            return mb_strtolower(trim($c->name));
        });

        $created = 0;
        $updated = 0;
        $skipped = 0;
        $errors = [];
        $row = 1;

        while (($data = fgetcsv($handle)) !== false) {
            $row++;

            try {
                $getValue = function ($key) use ($data, $headerMap) {
                    if (!isset($headerMap[$key])) return null;
                    $val = $data[$headerMap[$key]] ?? null;
                    return ($val !== null && $val !== '') ? trim($val) : null;
                };

                $name = $getValue('name');
                if (!$name) {
                    $skipped++;
                    continue;
                }

                $sku = $getValue('sku');
                $id = $getValue('id');

                // Tìm sản phẩm existing
                $existing = null;
                if ($mode !== 'create') {
                    if ($sku) {
                        $existing = Product::where('sku', $sku)->first();
                    }
                    if (!$existing && $id) {
                        $existing = Product::find($id);
                    }
                }

                if ($existing && $mode === 'create') {
                    $skipped++;
                    continue;
                }

                // Prepare data
                $productData = ['name' => $name];

                if ($sku !== null) $productData['sku'] = $sku;
                if ($getValue('brand') !== null) $productData['brand'] = $getValue('brand');
                if ($getValue('price') !== null) $productData['price'] = floatval($getValue('price'));
                if ($getValue('sale_price') !== null) $productData['sale_price'] = floatval($getValue('sale_price'));
                if ($getValue('stock') !== null) $productData['stock'] = intval($getValue('stock'));
                if ($getValue('gender') !== null) $productData['gender'] = $getValue('gender');
                if ($getValue('description') !== null) $productData['description'] = $getValue('description');
                if ($getValue('thumbnail') !== null) $productData['thumbnail'] = $getValue('thumbnail');
                if ($getValue('weight') !== null) $productData['weight'] = $getValue('weight');
                if ($getValue('frame_width') !== null) $productData['frame_width'] = $getValue('frame_width');
                if ($getValue('lens_width') !== null) $productData['lens_width'] = $getValue('lens_width');
                if ($getValue('lens_height') !== null) $productData['lens_height'] = $getValue('lens_height');
                if ($getValue('bridge_width') !== null) $productData['bridge_width'] = $getValue('bridge_width');
                if ($getValue('temple_length') !== null) $productData['temple_length'] = $getValue('temple_length');
                if ($getValue('meta_title') !== null) $productData['meta_title'] = $getValue('meta_title');
                if ($getValue('meta_desc') !== null) $productData['meta_desc'] = $getValue('meta_desc');
                if ($getValue('meta_keywords') !== null) $productData['meta_keywords'] = $getValue('meta_keywords');

                // Boolean fields
                if ($getValue('is_active') !== null) $productData['is_active'] = in_array($getValue('is_active'), ['1', 'true', 'yes', 'có']);
                if ($getValue('is_featured') !== null) $productData['is_featured'] = in_array($getValue('is_featured'), ['1', 'true', 'yes', 'có']);
                if ($getValue('is_new') !== null) $productData['is_new'] = in_array($getValue('is_new'), ['1', 'true', 'yes', 'có']);

                // Array fields (pipe-separated: val1|val2|val3)
                if ($getValue('colors') !== null) $productData['colors'] = array_filter(explode('|', $getValue('colors')));
                if ($getValue('color_names') !== null) $productData['color_names'] = array_filter(explode('|', $getValue('color_names')));
                if ($getValue('materials') !== null) $productData['materials'] = array_filter(explode('|', $getValue('materials')));
                if ($getValue('frame_styles') !== null) $productData['frame_styles'] = array_filter(explode('|', $getValue('frame_styles')));
                if ($getValue('face_shapes') !== null) $productData['face_shapes'] = array_filter(explode('|', $getValue('face_shapes')));
                if ($getValue('images') !== null) $productData['images'] = array_filter(explode('|', $getValue('images')));
                if ($getValue('color_variants') !== null) {
                    $decodedVariants = json_decode($getValue('color_variants'), true);
                    if (!is_array($decodedVariants)) {
                        throw new \RuntimeException('Color Variants JSON không hợp lệ');
                    }
                    $productData['color_variants'] = $this->normalizeColorVariants(
                        $decodedVariants,
                        $productData['colors'] ?? ($existing?->colors ?? [])
                    );
                }

                // Category by name
                $catName = $getValue('category_name');
                if ($catName) {
                    $cat = $categories[mb_strtolower(trim($catName))] ?? null;
                    if ($cat) {
                        $productData['category_id'] = $cat->id;
                    }
                }

                if ($existing) {
                    // Update
                    $existing->update($productData);
                    $updated++;
                } else {
                    // Create
                    if (!isset($productData['price'])) $productData['price'] = 0;
                    $productData['slug'] = VietnameseSlug::make($name);
                    $slugExists = Product::where('slug', $productData['slug'])->exists();
                    if ($slugExists) {
                        $productData['slug'] .= '-' . time() . '-' . $row;
                    }
                    Product::create($productData);
                    $created++;
                }
            } catch (\Exception $e) {
                $errors[] = "Dòng {$row}: " . $e->getMessage();
            }
        }

        fclose($handle);

        if ($created > 0 || $updated > 0) {
            ProductCatalogCache::bump();
        }

        return response()->json([
            'success' => true,
            'message' => "Import hoàn tất: {$created} tạo mới, {$updated} cập nhật, {$skipped} bỏ qua",
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => array_slice($errors, 0, 10), // Max 10 errors
        ]);
    }

    /**
     * Download import template
     */
    public function importTemplate()
    {
        $headers = [
            'SKU', 'Tên sản phẩm', 'Danh mục', 'Thương hiệu',
            'Giá gốc', 'Giá khuyến mãi', 'Tồn kho',
            'Giới tính', 'Màu sắc', 'Tên màu',
            'Chất liệu', 'Kiểu gọng', 'Khuôn mặt',
            'Cân nặng', 'Chiều rộng gọng', 'Chiều rộng tròng', 'Chiều cao tròng',
            'Chiều rộng cầu', 'Chiều dài càng',
            'Mô tả ngắn', 'Ảnh đại diện',
            'Hoạt động', 'Nổi bật', 'Mới',
        ];

        $sampleRow = [
            'GL-001', 'Kính Aviator Classic', 'Kính mát', 'Glass',
            '1500000', '1200000', '50',
            'unisex', '#c9a96e|#333333', 'Vàng|Đen',
            'Titanium', 'Phi công', 'Oval|Tròn',
            '25g', '140mm', '55mm', '45mm',
            '18mm', '145mm',
            'Kính phi công cổ điển', '',
            '1', '1', '0',
        ];

        $callback = function () use ($headers, $sampleRow) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF");
            fputcsv($file, $headers);
            fputcsv($file, $sampleRow);
            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="mau-import-san-pham.csv"',
        ]);
    }

    /**
     * Sync addon group IDs for a product (pivot table)
     */
    private function syncAddonGroups(Product $product, array $groupIds): void
    {
        $product->addonGroups()->sync($groupIds);

        // Remove prices for options no longer in selected groups
        $validOptionIds = ProductAddonGroup::whereIn('id', $groupIds)
            ->with('options')
            ->get()
            ->pluck('options.*.id')
            ->flatten()
            ->toArray();

        $product->addonPrices()
            ->whereNotIn('option_id', $validOptionIds)
            ->delete();
    }

    /**
     * Sync per-product addon prices
     * Expected: [{option_id: 1, additional_price: 200000, is_available: true}, ...]
     */
    private function syncAddonPrices(Product $product, array $prices): void
    {
        foreach ($prices as $priceData) {
            if (empty($priceData['option_id'])) continue;

            ProductAddonPrice::updateOrCreate(
                [
                    'product_id' => $product->id,
                    'option_id' => $priceData['option_id'],
                ],
                [
                    'additional_price' => $priceData['additional_price'] ?? 0,
                    'is_available' => $priceData['is_available'] ?? true,
                ]
            );
        }
    }

    /**
     * Clone a product with unique slug
     */
    public function clone(Product $product)
    {
        // Generate unique slug
        $baseSlug = preg_replace('/-copy(-\d+)?$/', '', $product->slug);
        $newSlug = $baseSlug . '-copy';
        $counter = 1;
        while (Product::where('slug', $newSlug)->exists()) {
            $counter++;
            $newSlug = $baseSlug . '-copy-' . $counter;
        }

        // Generate unique SKU
        $newSku = $product->sku ? $product->sku . '-COPY' : null;
        if ($newSku) {
            $skuCounter = 1;
            while (Product::where('sku', $newSku)->exists()) {
                $skuCounter++;
                $newSku = $product->sku . '-COPY-' . $skuCounter;
            }
        }

        // Clone product
        $newProduct = $product->replicate();
        $newProduct->name = $product->name . ' (Bản sao)';
        $newProduct->slug = $newSlug;
        $newProduct->sku = $newSku;
        $newProduct->is_active = false; // Start as inactive
        $newProduct->views = 0;
        $newProduct->sold = 0;
        $newProduct->save();

        // Clone addon group associations
        try {
            $groupIds = $product->addonGroups()->pluck('product_addon_groups.id')->toArray();
            if (!empty($groupIds)) {
                $newProduct->addonGroups()->attach($groupIds);
            }

            // Clone addon prices
            foreach ($product->addonPrices as $price) {
                ProductAddonPrice::create([
                    'product_id' => $newProduct->id,
                    'option_id' => $price->option_id,
                    'additional_price' => $price->additional_price,
                    'is_available' => $price->is_available,
                ]);
            }
        } catch (\Exception $e) {
            // Addon tables may not exist, skip silently
        }

        ProductCatalogCache::bump();

        return response()->json([
            'message' => 'Đã nhân bản sản phẩm thành công',
            'product' => $newProduct->load('category'),
        ]);
    }

    /**
     * Bulk synchronize addon option prices globally or with filter by old price.
     * Snapshot the state before update for rollback.
     */
    public function bulkSyncOptionPrice(\Illuminate\Http\Request $request)
    {
        $data = $request->validate([
            'option_id' => 'required|integer|exists:product_addon_options,id',
            'additional_price' => 'required|numeric|min:0',
            'is_available' => 'required|boolean',
            'filter_by_old_price' => 'required|boolean',
            'old_price' => 'nullable|numeric|min:0',
            'apply_to' => 'required|string|in:linked,all,category',
            'category_ids' => 'nullable|array',
            'category_ids.*' => 'integer|exists:categories,id',
        ]);

        $optionId = $data['option_id'];
        $newPrice = $data['additional_price'];
        $isAvailable = $data['is_available'];
        $filterByOldPrice = $data['filter_by_old_price'];
        $oldPrice = $data['old_price'] !== null ? floatval($data['old_price']) : null;
        $applyTo = $data['apply_to'];
        $categoryIds = $data['category_ids'] ?? [];

        try {
            $option = \App\Models\ProductAddonOption::findOrFail($optionId);
            $groupId = $option->group_id;

            // 1. Determine target product IDs
            if ($applyTo === 'all') {
                $productIds = \App\Models\Product::pluck('id')->toArray();
            } elseif ($applyTo === 'category' && !empty($categoryIds)) {
                $productIds = \DB::table('category_product')
                    ->whereIn('category_id', $categoryIds)
                    ->pluck('product_id')
                    ->merge(
                        \App\Models\Product::whereIn('category_id', $categoryIds)->pluck('id')
                    )
                    ->unique()
                    ->toArray();
            } else {
                // 'linked' (Default behavior)
                $productIds = \DB::table('product_addon_group_product')
                    ->where('group_id', $groupId)
                    ->pluck('product_id')
                    ->toArray();
            }

            if (empty($productIds)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Không tìm thấy sản phẩm nào phù hợp với phạm vi áp dụng đã chọn.'
                ], 422);
            }

            $result = \DB::transaction(function () use ($productIds, $optionId, $groupId, $newPrice, $isAvailable, $filterByOldPrice, $oldPrice) {
                // Ensure all target products are linked to this addon group
                $existingGroupRelations = \DB::table('product_addon_group_product')
                    ->where('group_id', $groupId)
                    ->whereIn('product_id', $productIds)
                    ->pluck('product_id')
                    ->toArray();

                $missingGroupRelationIds = array_diff($productIds, $existingGroupRelations);
                if (!empty($missingGroupRelationIds)) {
                    $insertData = [];
                    foreach ($missingGroupRelationIds as $mId) {
                        $insertData[] = [
                            'product_id' => $mId,
                            'group_id' => $groupId,
                        ];
                    }
                    \DB::table('product_addon_group_product')->insert($insertData);
                }

                // 2. Query all existing prices for this option across target products
                $existingPricesQuery = \App\Models\ProductAddonPrice::whereIn('product_id', $productIds)
                    ->where('option_id', $optionId);

                if ($filterByOldPrice && $oldPrice !== null) {
                    $existingPricesQuery->where('additional_price', $oldPrice);
                }

                $existingPrices = $existingPricesQuery->get();

                // 3. Create a snapshot of the current states of these products
                $snapshot = [];
                $affectedProductIds = [];

                // Record existing prices
                foreach ($existingPrices as $priceRecord) {
                    $snapshot[] = [
                        'product_id' => $priceRecord->product_id,
                        'additional_price' => $priceRecord->additional_price,
                        'is_available' => $priceRecord->is_available,
                        'existed' => true,
                    ];
                    $affectedProductIds[] = $priceRecord->product_id;
                }

                // If not filtering by old price, we also check if there are products that don't have a record yet
                // Or if filtering by old price = 0, we can also check products without records
                if (!$filterByOldPrice || ($filterByOldPrice && $oldPrice == 0)) {
                    $missingProductIds = array_diff($productIds, $affectedProductIds);
                    foreach ($missingProductIds as $missingId) {
                        $snapshot[] = [
                            'product_id' => $missingId,
                            'additional_price' => 0.0,
                            'is_available' => true,
                            'existed' => false,
                        ];
                    }
                }

                if (empty($snapshot)) {
                    return [
                        'success' => false,
                        'message' => 'Không tìm thấy sản phẩm nào khớp với điều kiện giá cũ để đồng bộ.'
                    ];
                }

                // 4. Perform the update / create
                foreach ($snapshot as $snap) {
                    \App\Models\ProductAddonPrice::updateOrCreate(
                        [
                            'product_id' => $snap['product_id'],
                            'option_id' => $optionId,
                        ],
                        [
                            'additional_price' => $newPrice,
                            'is_available' => $isAvailable,
                        ]
                    );
                }

                // 5. Create a sync log record
                $log = \App\Models\AddonPriceSyncLog::create([
                    'option_id' => $optionId,
                    'old_price' => $filterByOldPrice ? $oldPrice : null,
                    'new_price' => $newPrice,
                    'is_available' => $isAvailable,
                    'affected_count' => count($snapshot),
                    'snapshot' => $snapshot,
                ]);

                return [
                    'success' => true,
                    'message' => 'Đồng bộ giá hàng loạt thành công. Đã cập nhật ' . count($snapshot) . ' sản phẩm.',
                    'log_id' => $log->id,
                ];
            });

            ProductCatalogCache::bump();

            return response()->json($result);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get recent addon price sync logs.
     */
    public function getSyncLogs()
    {
        try {
            $logs = \App\Models\AddonPriceSyncLog::with('option.group')
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();
            return response()->json($logs);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * Revert a specific bulk option price sync action using its snapshot.
     */
    public function revertSyncOptionPrice($logId)
    {
        try {
            $log = \App\Models\AddonPriceSyncLog::findOrFail($logId);

            if ($log->reverted_at !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Lịch sử đồng bộ này đã được hoàn tác trước đó.'
                ], 422);
            }

            \DB::transaction(function () use ($log) {
                $snapshot = $log->snapshot;
                $optionId = $log->option_id;

                foreach ($snapshot as $snap) {
                    if ($snap['existed']) {
                        // Restore previous values
                        \App\Models\ProductAddonPrice::updateOrCreate(
                            [
                                'product_id' => $snap['product_id'],
                                'option_id' => $optionId,
                            ],
                            [
                                'additional_price' => $snap['additional_price'],
                                'is_available' => $snap['is_available'],
                            ]
                        );
                    } else {
                        // Delete if it didn't exist before this sync
                        \App\Models\ProductAddonPrice::where('product_id', $snap['product_id'])
                            ->where('option_id', $optionId)
                            ->delete();
                    }
                }

                $log->update([
                    'reverted_at' => now(),
                ]);
            });

            ProductCatalogCache::bump();

            return response()->json([
                'success' => true,
                'message' => 'Hoàn tác đồng bộ giá thành công. Đã khôi phục giá gốc của ' . $log->affected_count . ' sản phẩm.'
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }
}
