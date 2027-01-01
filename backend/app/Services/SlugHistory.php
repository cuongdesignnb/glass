<?php

namespace App\Services;

use App\Models\Article;
use App\Models\Collection;
use App\Models\Product;
use App\Models\SlugRedirect;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Owns explicit slug changes and resolves historical public URLs.
 *
 * A history row points to an entity ID rather than another slug. Therefore
 * every historical URL resolves directly to the entity's current slug even
 * after that entity is renamed more than once.
 */
final class SlugHistory
{
    public const PRODUCT = 'product';
    public const ARTICLE = 'article';
    public const COLLECTION = 'collection';

    /** @var array<string, class-string<Model>> */
    private const ENTITY_MAP = [
        self::PRODUCT => Product::class,
        self::ARTICLE => Article::class,
        self::COLLECTION => Collection::class,
    ];

    /** @return list<string> */
    public static function types(): array
    {
        return array_keys(self::ENTITY_MAP);
    }

    /** @return class-string<Model> */
    public static function modelClass(string $entityType): string
    {
        if (! isset(self::ENTITY_MAP[$entityType])) {
            throw new \InvalidArgumentException('Unsupported slug entity type.');
        }

        return self::ENTITY_MAP[$entityType];
    }

    public static function entity(string $entityType, int $entityId): ?Model
    {
        $class = self::modelClass($entityType);

        return $class::query()->find($entityId);
    }

    public static function isAvailable(string $entityType, string $slug, ?int $entityId = null): bool
    {
        if ($slug === '') {
            return false;
        }

        $class = self::modelClass($entityType);

        $current = $class::query()->where('slug', $slug);
        if ($entityId !== null) {
            $current->where('id', '!=', $entityId);
        }
        if ($current->exists()) {
            return false;
        }

        $historical = SlugRedirect::query()
            ->where('entity_type', $entityType)
            ->where('old_slug', $slug);
        if ($entityId !== null) {
            $historical->where('entity_id', '!=', $entityId);
        }

        return ! $historical->exists();
    }

    /**
     * Change an entity's slug atomically and record its previous slug.
     *
     * A historical slug belonging to the same entity may be reused (revert).
     * Its old history row is removed before recording the current slug, which
     * prevents a redirect loop while retaining all other history rows.
     */
    public static function change(Model $entity, string $entityType, string $newSlug): Model
    {
        $class = self::modelClass($entityType);

        return DB::transaction(function () use ($class, $entity, $entityType, $newSlug): Model {
            /** @var Model $locked */
            $locked = $class::query()
                ->lockForUpdate()
                ->findOrFail($entity->getKey());

            $currentSlug = (string) $locked->getAttribute('slug');
            if ($currentSlug === $newSlug) {
                return $locked->fresh() ?? $locked;
            }

            if ($newSlug === '' || ! self::isAvailable($entityType, $newSlug, (int) $locked->getKey())) {
                throw ValidationException::withMessages([
                    'slug' => 'Slug này đang được sử dụng bởi một URL khác.',
                ]);
            }

            // Reusing this entity's historical slug is a supported revert.
            SlugRedirect::query()
                ->where('entity_type', $entityType)
                ->where('entity_id', $locked->getKey())
                ->where('old_slug', $newSlug)
                ->delete();

            SlugRedirect::create([
                'entity_type' => $entityType,
                'entity_id' => $locked->getKey(),
                'old_slug' => $currentSlug,
            ]);

            $locked->forceFill(['slug' => $newSlug])->save();

            return $locked->fresh() ?? $locked;
        });
    }

    /**
     * Record a direct redirect from a secondary article's current slug to a
     * different, published primary article without changing either slug.
     * The source article continues to win while it is published; the mapping
     * becomes active only after the source is unpublished.
     */
    public static function recordArticleConsolidationRedirect(Article $source, Article $target): SlugRedirect
    {
        $sourceId = (int) $source->getKey();
        $targetId = (int) $target->getKey();
        if ($sourceId === $targetId) {
            throw ValidationException::withMessages([
                'slug' => 'Nguồn và đích chuyển hướng phải là hai bài viết khác nhau.',
            ]);
        }

        $articleIds = [$sourceId, $targetId];
        sort($articleIds, SORT_NUMERIC);

        return DB::transaction(function () use ($articleIds, $sourceId, $targetId): SlugRedirect {
            $articles = Article::query()
                ->whereIn('id', $articleIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var Article|null $lockedSource */
            $lockedSource = $articles->get($sourceId);
            /** @var Article|null $lockedTarget */
            $lockedTarget = $articles->get($targetId);
            if ($lockedSource === null || $lockedTarget === null) {
                throw ValidationException::withMessages([
                    'slug' => 'Không tìm thấy bài viết nguồn hoặc bài viết đích.',
                ]);
            }

            $sourceSlug = (string) $lockedSource->slug;
            $targetSlug = (string) $lockedTarget->slug;
            if ($sourceSlug === '' || $targetSlug === '' || $sourceSlug === $targetSlug) {
                throw ValidationException::withMessages([
                    'slug' => 'Slug nguồn và đích phải hợp lệ và khác nhau.',
                ]);
            }

            if (! $lockedTarget->is_published) {
                throw ValidationException::withMessages([
                    'slug' => 'Bài viết đích phải được xuất bản trước khi tạo chuyển hướng.',
                ]);
            }

            if (! $lockedSource->is_published) {
                throw ValidationException::withMessages([
                    'slug' => 'Bài viết nguồn phải còn được xuất bản để chuyển hướng chưa được kích hoạt.',
                ]);
            }

            $currentOwner = Article::query()->where('slug', $sourceSlug)->first();
            if ($currentOwner === null || (int) $currentOwner->getKey() !== $sourceId) {
                throw ValidationException::withMessages([
                    'slug' => 'Slug nguồn không còn thuộc bài viết nguồn.',
                ]);
            }

            $existing = SlugRedirect::query()
                ->where('entity_type', self::ARTICLE)
                ->where('old_slug', $sourceSlug)
                ->lockForUpdate()
                ->first();
            if ($existing !== null) {
                if ((int) $existing->entity_id === $targetId) {
                    return $existing;
                }

                throw ValidationException::withMessages([
                    'slug' => 'Slug nguồn đã được gán cho một chuyển hướng khác.',
                ]);
            }

            return SlugRedirect::create([
                'entity_type' => self::ARTICLE,
                'entity_id' => $targetId,
                'old_slug' => $sourceSlug,
            ]);
        });
    }

    /**
     * Import one historical slug that was changed before history existed.
     *
     * Returns READY/RECORDED when the row can be (or was) written, EXISTS when
     * it is already there, or the reason it was refused. Running it again never
     * creates duplicates and never overwrites an existing mapping.
     *
     * $verifiedCurrentSlug is the slug the entity had when the mapping was
     * checked by hand. If it changed since, the mapping must be checked again.
     */
    public static function backfill(
        string $entityType,
        int $entityId,
        string $oldSlug,
        string $verifiedCurrentSlug,
        bool $write,
    ): string {
        return DB::transaction(function () use ($entityType, $entityId, $oldSlug, $verifiedCurrentSlug, $write): string {
            $class = self::modelClass($entityType);

            if ($oldSlug === '' || $oldSlug === $verifiedCurrentSlug) {
                return 'INVALID';
            }

            $history = SlugRedirect::query()
                ->where('entity_type', $entityType)
                ->where('old_slug', $oldSlug)
                ->first();
            if ($history !== null) {
                return (int) $history->entity_id === $entityId ? 'EXISTS' : 'CONFLICT';
            }

            /** @var Model|null $entity */
            $entity = $class::query()->lockForUpdate()->find($entityId);

            return match (true) {
                $entity === null => 'MISSING',
                ! self::isPubliclyVisible($entityType, $entity) => 'HIDDEN',
                (string) $entity->getAttribute('slug') !== $verifiedCurrentSlug => 'CHANGED',
                $class::query()->where('slug', $oldSlug)->exists() => 'IN_USE',
                ! $write => 'READY',
                default => tap('RECORDED', fn () => SlugRedirect::create([
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'old_slug' => $oldSlug,
                ])),
            };
        });
    }

    /**
     * Build the public 308 response for a historical slug, or return null.
     * The current entity is resolved by ID and must still be publicly visible.
     */
    public static function publicRedirect(
        string $entityType,
        string $slug,
        Request $request,
        string $pathPrefix,
    ): ?RedirectResponse {
        if ($slug === '' || ctype_digit($slug)) {
            return null;
        }

        $class = self::modelClass($entityType);
        $current = $class::query()->where('slug', $slug)->first();
        if ($current !== null && (
            $entityType !== self::ARTICLE
            || (bool) $current->getAttribute('is_published')
        )) {
            // Preserve the fast path for every current public slug. A
            // consolidation mapping may only take over an unpublished
            // article URL, never a live page.
            return null;
        }

        $history = SlugRedirect::query()
            ->where('entity_type', $entityType)
            ->where('old_slug', $slug)
            ->first();

        if ($current !== null && (
            $history === null
            || (int) $history->entity_id === (int) $current->getKey()
        )) {
            return null;
        }

        if ($history === null) {
            return null;
        }

        $entity = $class::query()->find($history->entity_id);
        if (
            $entity === null
            || ! self::isPubliclyVisible($entityType, $entity)
            || (string) $entity->getAttribute('slug') === $slug
        ) {
            return null;
        }

        $baseUrl = rtrim((string) config('app.url'), '/');
        if ($baseUrl === '') {
            $baseUrl = $request->getSchemeAndHttpHost();
        }

        $target = $baseUrl.'/'.trim($pathPrefix, '/').'/'.$entity->slug;
        // Symfony's normalized query string can collapse repeated keys. Use
        // the raw server value first so repeated, encoded and empty values
        // survive the permanent redirect exactly as requested.
        $query = $request->server->get('QUERY_STRING');
        if (! is_string($query)) {
            $query = $request->getQueryString();
        }
        if ($query !== null && $query !== '') {
            $target .= '?'.$query;
        }

        return redirect()->away($target, 308);
    }

    private static function isPubliclyVisible(string $entityType, Model $entity): bool
    {
        return match ($entityType) {
            self::PRODUCT => (bool) $entity->getAttribute('is_active'),
            self::ARTICLE => (bool) $entity->getAttribute('is_published'),
            self::COLLECTION => (bool) $entity->getAttribute('is_active'),
            default => false,
        };
    }
}
