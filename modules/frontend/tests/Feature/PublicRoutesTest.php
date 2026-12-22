<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Settings\Models\SiteSetting;

uses(RefreshDatabase::class);

it('resolves the public page by name and returns its metadata', function (string $name, string $path, string $component): void {
    expect(route($name))->toBe(url($path));

    $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('frontend::'.$component)
        ->has('seo.title')
        ->where('seo.url', url($path))
        ->where('seo.image', url(config('seo.image')))
        ->missing('seo.schema')
        ->missing('seo.canonical_url'));
})->with([
    ['home', '/', 'home'],
    ['about', '/about', 'about'],
    ['articles.index', '/articles', 'articles/index'],
    ['projects', '/projects', 'projects'],
    ['photography', '/photography', 'photography'],
    ['speaking', '/speaking', 'speaking'],
    ['uses', '/uses', 'uses'],
    ['contact', '/contact', 'contact'],
]);

it('only includes the public portrait in the about page and person metadata', function (): void {
    $setting = SiteSetting::create(['key' => 'portrait_image', 'value' => '/images/portrait.jpg']);
    $this->get(route('about'))->assertOk()->assertDontSee('portrait.jpg')
        ->assertInertia(fn (Assert $page) => $page
            ->where('portraitImage', '/images/about.jpg')
            ->where('seo.type', 'profile')
            ->where('jsonLd.@type', 'Person')
            ->where('jsonLd.url', route('about')));

    $setting->update(['is_public' => true]);
    $this->get(route('about'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('portraitImage', '/images/portrait.jpg')
        ->where('seo.image', url('/images/portrait.jpg'))
        ->where('jsonLd.image', url('/images/portrait.jpg')));
});
