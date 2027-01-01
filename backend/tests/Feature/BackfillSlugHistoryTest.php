<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\SlugRedirect;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackfillSlugHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_writes_nothing_and_apply_is_idempotent(): void
    {
        $product = $this->product('ten-moi');
        $file = $this->mapping([$this->row($product->id, 'ten-cu', 'ten-moi')]);

        $this->artisan('slugs:backfill', ['file' => $file])
            ->expectsOutputToContain('SUMMARY READY=1 TOTAL=1')->assertSuccessful();
        $this->assertDatabaseCount('slug_redirects', 0);
        $this->getJson('/api/public/products/ten-cu')->assertNotFound();

        $this->artisan('slugs:backfill', ['file' => $file, '--apply' => true])
            ->expectsOutputToContain('SUMMARY RECORDED=1 TOTAL=1')->assertSuccessful();
        $this->artisan('slugs:backfill', ['file' => $file, '--apply' => true])
            ->expectsOutputToContain('SUMMARY EXISTS=1 TOTAL=1')->assertSuccessful();
        $this->assertDatabaseCount('slug_redirects', 1);
    }

    public function test_redirect_is_one_hop_and_keeps_unicode_repeated_and_empty_query_values(): void
    {
        $product = $this->product('ten-moi');
        $this->artisan('slugs:backfill', [
            'file' => $this->mapping([$this->row($product->id, 'ten-cu', 'ten-moi')]),
            '--apply' => true,
        ])->assertSuccessful();

        foreach ([
            '',
            '?color=%C4%90en&option_ids=60,73,85',
            '?color=Rose%20Gold&color=B%E1%BA%A1c&empty=',
        ] as $query) {
            $response = $this->get('/api/public/products/ten-cu'.$query)->assertStatus(308);
            $this->assertStringEndsWith('/san-pham/ten-moi'.$query, (string) $response->headers->get('Location'));
        }

        $this->getJson('/api/public/products/ten-moi')->assertOk()->assertJsonPath('id', $product->id);
    }

    public function test_unsafe_mappings_are_reported_and_never_written(): void
    {
        $live = $this->product('dang-ban');
        $other = $this->product('san-pham-khac');
        $hidden = $this->product('dang-an', false);
        SlugRedirect::create(['entity_type' => 'product', 'entity_id' => $other->id, 'old_slug' => 'da-co-chu']);

        $file = $this->mapping([
            $this->row(999999, 'cu-1', 'khong-ton-tai'),
            $this->row($hidden->id, 'cu-2', 'dang-an'),
            $this->row($live->id, 'cu-3', 'slug-da-doi-sau-khi-kiem-tra'),
            $this->row($live->id, 'san-pham-khac', 'dang-ban'),
            $this->row($live->id, 'da-co-chu', 'dang-ban'),
            $this->row($live->id, 'dang-ban', 'dang-ban'),
        ]);

        $this->artisan('slugs:backfill', ['file' => $file, '--apply' => true])
            ->expectsOutputToContain('SUMMARY CHANGED=1 CONFLICT=1 HIDDEN=1 INVALID=1 IN_USE=1 MISSING=1 TOTAL=6')
            ->assertSuccessful();

        $this->assertDatabaseCount('slug_redirects', 1);
        $this->assertDatabaseHas('slug_redirects', ['old_slug' => 'da-co-chu', 'entity_id' => $other->id]);
    }

    public function test_a_malformed_file_changes_nothing(): void
    {
        $product = $this->product('ten-moi');
        $file = $this->mapping([$this->row($product->id, 'ten-cu', 'ten-moi'), ['entity_type' => 'user']]);

        $this->artisan('slugs:backfill', ['file' => $file, '--apply' => true])->assertFailed();
        $this->assertDatabaseCount('slug_redirects', 0);
    }

    public function test_committed_mapping_has_no_duplicates_chains_or_loops(): void
    {
        $rows = json_decode((string) file_get_contents(database_path('data/slug-backfill-20270101.json')), true);
        $old = array_column($rows, 'old_slug');

        $this->assertCount(47, $rows);
        $this->assertSame($old, array_values(array_unique($old)));
        $this->assertSame([], array_intersect($old, array_column($rows, 'current_slug')));
        // Different frame (39) and inconclusive photos (67): must not be redirected.
        $this->assertSame([], array_intersect([39, 67], array_column($rows, 'entity_id')));
    }

    private function row(int $id, string $old, string $current): array
    {
        return ['entity_type' => 'product', 'entity_id' => $id, 'old_slug' => $old, 'current_slug' => $current];
    }

    private function mapping(array $rows): string
    {
        $file = tempnam(sys_get_temp_dir(), 'slug');
        file_put_contents($file, json_encode($rows));
        $this->beforeApplicationDestroyed(fn () => @unlink($file));

        return $file;
    }

    private function product(string $slug, bool $active = true): Product
    {
        return Product::create([
            'name' => $slug, 'slug' => $slug, 'price' => 100000, 'gender' => ['unisex'],
            'colors' => [], 'color_names' => [], 'color_variants' => [], 'images' => [], 'image_alts' => [],
            'image_captions' => [], 'face_shapes' => [], 'frame_styles' => [], 'materials' => [],
            'prescription' => [], 'is_active' => $active,
        ]);
    }
}
