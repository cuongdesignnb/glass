<?php

namespace Tests\Feature;

use App\Models\Article;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArticleNeighbourLinksTest extends TestCase
{
    use RefreshDatabase;

    public function test_article_links_to_the_nearest_published_neighbours_only(): void
    {
        foreach (['a' => true, 'b' => false, 'c' => true, 'd' => true] as $slug => $published) {
            Article::create(['title' => "Bài {$slug}", 'slug' => $slug, 'content' => '<p>x</p>', 'is_published' => $published]);
        }

        $this->getJson('/api/public/articles/c')->assertOk()
            ->assertJsonPath('slug', 'c')
            ->assertJsonPath('previous_article', ['title' => 'Bài a', 'slug' => 'a'])
            ->assertJsonPath('next_article', ['title' => 'Bài d', 'slug' => 'd']);
        $this->getJson('/api/public/articles/a')->assertOk()->assertJsonPath('previous_article', null);
        $this->getJson('/api/public/articles/d')->assertOk()->assertJsonPath('next_article', null);
    }
}
