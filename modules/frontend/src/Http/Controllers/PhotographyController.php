<?php

declare(strict_types=1);

namespace Modules\Frontend\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use Modules\Photography\Interfaces\PhotoServiceInterface;
use Modules\Seo\Support\SEOData;
use Modules\Shared\Http\Controllers\BaseController;

class PhotographyController extends BaseController
{
    public function __construct(
        private readonly PhotoServiceInterface $photoService
    ) {}

    public function index(): Response
    {
        $photos = $this->photoService->getPublished()
            ->map(function ($photo) {
                return [
                    'slug'        => $photo->slug,
                    'title'       => $photo->title,
                    'description' => $photo->excerpt,
                    'date'        => $photo->published_at ? $photo->published_at->format('Y-m-d') : null,
                    'coverImage'  => $photo->cover_image?->imageUrl('card'),
                    'imageCount'  => $photo->images->count(),
                    'categories'  => $photo->categories->pluck('name')->toArray(),
                    'location'    => null,
                ];
            })->toArray();

        $seoData = new SEOData(
            title: 'Photography - '.config('seo.site_name', config('app.name')),
            description: 'A visual journal capturing moments through my lens. From landscapes to street scenes, each collection tells its own story.',
            author: config('seo.author', 'Karthick'),
            image: config('seo.image'),
            url: url('/photography'),
            type: 'website',
            site_name: config('seo.site_name', config('app.name')),
            twitter_card: config('seo.twitter.card', 'summary_large_image'),
            twitter_site: config('seo.twitter.site'),
            twitter_creator: config('seo.twitter.creator'),
            robots: config('seo.robots', 'index,follow'),
            locale: config('seo.locale', 'en_US'),
        );

        return Inertia::render('frontend::photography', [
            'photos' => $photos,
            'seo'    => $seoData->toPageProps(),
        ]);
    }

    public function show(string $slug): Response
    {
        $photo = $this->photoService->findPublishedBySlug($slug);

        if (! $photo) {
            abort(404);
        }

        // Get image data with both card conversions and full URLs
        $images = $photo->images->map(function ($media) {
            return [
                'card_url' => $media->imageUrl('card'),
                'full_url' => $media->getUrl(),
                'alt'      => $media->alt ?: 'Gallery image',
            ];
        })->toArray();

        // Get cover image URL if available
        $coverImageUrl = $photo->cover_image?->getUrl() ?? '';

        // Get SEO data from the photo model
        $seoData = $photo->getDynamicSEOData();

        $jsonLd = [
            '@context'      => 'https://schema.org',
            '@type'         => 'ImageGallery',
            'name'          => $seoData->title ?? $photo->title,
            'description'   => $seoData->description ?? $photo->excerpt,
            'image'         => $coverImageUrl ?: config('seo.image'),
            'url'           => $seoData->url,
            'datePublished' => $photo->published_at?->toISOString(),
            'dateModified'  => $photo->updated_at->toISOString(),
            'author'        => [
                '@type' => 'Person',
                'name'  => config('seo.author', 'Karthick'),
                'url'   => url('/'),
            ],
            'numberOfItems' => count($images),
        ];

        return Inertia::render('frontend::photography/show', [
            'photo'  => [
                'slug'        => $photo->slug,
                'title'       => $photo->title,
                'description' => $photo->description,
                'date'        => $photo->published_at ? $photo->published_at->format('Y-m-d') : null,
                'categories'  => $photo->categories,
                'cover_image' => $coverImageUrl,
                'images'      => $images,
                'image_count' => count($images),
            ],
            'seo'    => $seoData->toPageProps(),
            'jsonLd' => $jsonLd,
        ]);
    }
}
