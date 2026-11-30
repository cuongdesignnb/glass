<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * updated_at feeds the public "dateModified" / sitemap lastmod, so a page view
 * must bump the counter without touching it.
 */
class ViewCountKeepsUpdatedAtTest extends TestCase
{
    use RefreshDatabase;

    public function test_article_view_does_not_change_updated_at(): void
    {
        Cache::flush();
        $article = Article::create([
            'title' => 'Bài thử', 'slug' => 'bai-thu', 'excerpt' => 'x', 'content' => '<p>x</p>',
            'is_published' => true, 'published_at' => now()->subDay(), 'views' => 3,
        ]);
        $old = now()->subDays(10)->startOfSecond();
        Article::whereKey($article->id)->toBase()->update(['updated_at' => $old]);

        $this->getJson('/api/public/articles/bai-thu')->assertOk()->assertJsonPath('views', 4);

        $fresh = Article::findOrFail($article->id);
        $this->assertSame(4, $fresh->views);
        $this->assertTrue($fresh->updated_at->equalTo($old), 'updated_at moved after a view');
    }

    public function test_product_view_does_not_change_updated_at(): void
    {
        Cache::flush();
        $cat = Category::create(['name' => 'C', 'slug' => 'c', 'is_active' => true]);
        $product = Product::create([
            'name' => 'P', 'slug' => 'p', 'price' => 1000, 'category_id' => $cat->id,
            'is_active' => true, 'views' => 1,
        ]);
        $old = now()->subDays(10)->startOfSecond();
        Product::whereKey($product->id)->toBase()->update(['updated_at' => $old]);

        $this->getJson('/api/public/products/p')->assertOk();

        $fresh = Product::findOrFail($product->id);
        $this->assertSame(2, $fresh->views);
        $this->assertTrue($fresh->updated_at->equalTo($old), 'updated_at moved after a view');
    }
}
