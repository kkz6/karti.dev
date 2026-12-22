<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Auth\Models\User;
use Modules\Media\Models\Media;
use Modules\Photography\Models\Photo;
use Modules\Photography\Repositories\PhotoRepository;
use Modules\Profile\Models\WorkExperience;

uses(RefreshDatabase::class);

function publishedGalleryWithImage(int $number): Photo
{
    $photo = Photo::create([
        'title'    => 'Gallery '.$number, 'slug' => 'gallery-'.$number, 'status' => 'published',
        'featured' => true, 'sort_order' => $number, 'published_at' => now()->subDay(),
    ]);
    $attributes = [
        'disk'      => 'public', 'directory' => 'gallery', 'filename' => 'image-'.$number, 'extension' => 'jpg',
        'mime_type' => 'image/jpeg', 'aggregate_type' => 'image', 'size' => 10,
    ];
    $media = Media::withoutEvents(fn () => Media::forceCreate($attributes));
    Media::withoutEvents(fn () => Media::forceCreate([
        ...$attributes, 'original_media_id' => $media->id, 'variant_name' => 'card', 'directory' => 'gallery/cards',
    ]));
    $photo->attachMedia($media->id, ['gallery', 'cover']);

    return $photo;
}

it('keeps repository filters separate across slugs, lists and reordering', function () {
    $first  = publishedGalleryWithImage(1);
    $second = publishedGalleryWithImage(2);
    $third  = publishedGalleryWithImage(3);
    $repo   = app(PhotoRepository::class);

    expect($repo->findBySlug($first->slug)?->id)->toBe($first->id)
        ->and($repo->findBySlug($second->slug)?->id)->toBe($second->id)
        ->and($repo->getFeatured(limit: 1))->toHaveCount(1)
        ->and($repo->getPublished())->toHaveCount(3);
    $ids = [$third->id, $second->id, $first->id];
    $repo->updateSortOrder($ids);
    expect($repo->getPublished()->modelKeys())->toBe($ids);
});

it('only clears an explicitly removed cover, leaving the gallery intact', function () {
    $photo   = publishedGalleryWithImage(1);
    $coverId = $photo->cover_image->id;
    $payload = [
        'photo_id' => $photo->id, 'image_ids' => [(string) $coverId], 'title' => 'Updated',
        'slug'     => $photo->slug, 'status' => 'published', 'sort_order' => 1, 'featured' => true,
    ];
    $url = route('admin.photography.update', $photo);
    $this->actingAs(User::factory()->create());
    $this->put($url, $payload)->assertSessionHasNoErrors()->assertRedirect();
    expect($photo->fresh()->cover_image?->id)->toBe($coverId);

    $this->put($url, [...$payload, 'cover_image' => ''])->assertSessionHasNoErrors()->assertRedirect();
    $updated = $photo->fresh();
    expect($updated->cover_image)->toBeNull()->and($updated->images->modelKeys())->toBe([$coverId]);
    $this->get(route('admin.photography.edit', $updated))->assertInertia(fn (Assert $page) => $page
        ->where('photo.cover_image', null)->where('photo.image_ids', [$coverId]));
});

it('hydrates one public gallery and keeps canonical, Open Graph and JSON-LD links in sync', function () {
    $gallery = publishedGalleryWithImage(1);
    publishedGalleryWithImage(2);
    $draft = publishedGalleryWithImage(3);
    $draft->update(['status' => 'draft']);
    $scheduled = publishedGalleryWithImage(4);
    $scheduled->update(['published_at' => now()->addDay()]);

    $url       = route('photography.show', $gallery->slug);
    $retrieved = [];
    Photo::retrieved(function (Photo $photo) use (&$retrieved) {
        $retrieved[] = $photo->id;
    });
    $this->get($url)->assertOk()
        ->assertSee('<link rel="canonical" href="'.$url.'"', false)
        ->assertSee('<meta property="og:url" content="'.$url.'"', false)
        ->assertInertia(fn (Assert $page) => $page->where('photo.slug', $gallery->slug)
            ->has('photo.images', 1)->where('seo.url', $url)->where('jsonLd.url', $url));
    expect(array_unique($retrieved))->toBe([$gallery->id]);

    $custom = 'https://example.test/photography/original';
    $gallery->updateSeo(['canonical_url' => $custom]);
    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('seo.url', $custom)->where('jsonLd.url', $custom));
    foreach ([$draft->slug, $scheduled->slug, 'missing'] as $slug) {
        $this->get(route('photography.show', $slug))->assertNotFound();
    }
});

it('limits the homepage to five galleries and loads media and card variants in batches', function () {
    $first   = publishedGalleryWithImage(1);
    $measure = function (int $expected): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $galleries = app(PhotoRepository::class)->getFeatured(limit: 5);
            expect($galleries)->toHaveCount($expected);
            foreach ($galleries as $gallery) {
                expect($gallery->images->first()->imageUrl('card'))->toContain('/gallery/cards/image-');
            }

            return count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };
    $single = $measure(1);
    foreach (range(2, 10) as $i) {
        publishedGalleryWithImage($i);
    }
    expect($measure(5))->toBe($single);
    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->has('featuredPhotos', 5)->where('featuredPhotos.0.slug', $first->slug)
        ->where('featuredPhotos.4.slug', 'gallery-5'));
});

it('uses a stable label for an unknown end date without implying a current role', function () {
    $role = WorkExperience::create(['company' => 'Studio', 'position' => 'Engineer', 'start_date' => '2022-01-01', 'featured' => true]);

    expect($role->duration)->toBe('Jan 2022 - Unknown');
    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->where('roles.0.end', 'Unknown'));
    $role->update(['current' => true]);
    expect($role->duration)->toBe('Jan 2022 - Present');
    $role->update(['current' => false, 'end_date' => '2024-02-01']);
    expect($role->duration)->toBe('Jan 2022 - Feb 2024');
});
