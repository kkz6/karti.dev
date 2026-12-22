<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Auth\Models\User;
use Modules\Blog\Models\Article;
use Modules\Blog\Models\Category;
use Modules\Blog\Models\Tag;
use Modules\Blog\Repositories\ArticleRepository;
use Modules\Blog\Repositories\CategoryRepository;
use Modules\Blog\Repositories\TagRepository;
use Modules\Seo\Models\Seo;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->author = User::factory()->create();
    $this->actingAs($this->author);
    $this->tag     = Tag::create(['name' => 'Travel', 'slug' => 'travel']);
    $this->payload = [
        'title'          => 'A first article', 'slug' => 'first-article', 'content' => '<p>First</p>',
        'category_id'    => Category::factory()->create()->id, 'tags' => [$this->tag->id],
        'featured_image' => ['27'], 'status' => 'published', 'seo' => ['title' => 'First title'],
    ];
});

it('saves the article, tags and SEO together by ID or slug without changing authors', function () {
    $this->post(route('admin.blog.store'), $this->payload)->assertSessionHasNoErrors();
    $article = Article::sole();
    expect($article->user_id)->toBe($this->author->id)
        ->and($article->tags->modelKeys())->toBe([$this->tag->id])
        ->and($article->seo->title)->toBe('First title')
        ->and((string) $article->featured_image)->toBe('27');

    $this->actingAs(User::factory()->create());
    $this->put(route('admin.blog.update', $article->slug), [
        ...$this->payload, 'tags' => null, 'seo' => ['title' => 'Updated'], 'featured_image' => [],
    ])->assertSessionHasNoErrors()->assertRedirect(route('admin.blog.edit', $article->id));
    $article->refresh();
    expect($article->user_id)->toBe($this->author->id)
        ->and($article->tags->modelKeys())->toBe([$this->tag->id])
        ->and($article->seo->title)->toBe('Updated')
        ->and($article->featured_image)->toBeNull();

    $this->put(route('admin.blog.update', $article->id), [...$this->payload, 'tags' => []])->assertSessionHasNoErrors();
    expect($article->fresh()->tags)->toBeEmpty();
});

it('rolls back article and tag changes if the SEO write fails', function (bool $editing) {
    $article = null;
    if ($editing) {
        $article = Article::factory()->create(['title' => 'Before']);
        $article->updateSeo(['title' => 'Before']);
    }
    Seo::saving(static function () {
        throw new RuntimeException('SEO write failed');
    });

    $this->withoutExceptionHandling();
    $submit = fn () => $editing
        ? $this->put(route('admin.blog.update', $article->id), $this->payload)
        : $this->post(route('admin.blog.store'), $this->payload);
    expect($submit)->toThrow(RuntimeException::class, 'SEO write failed');
    $this->assertDatabaseCount('article_tags', 0);
    $this->assertDatabaseCount('articles', $editing ? 1 : 0);
    if ($editing) {
        expect($article->fresh()->title)->toBe('Before')->and($article->fresh()->seo->title)->toBe('Before');
    }
})->with([false, true]);

it('does not carry filters between calls to the same blog repository', function () {
    $categories = app(CategoryRepository::class);
    $tags       = app(TagRepository::class);
    $articles   = app(ArticleRepository::class);
    $japan      = Category::factory()->create(['slug' => 'japan']);
    $india      = Category::factory()->create(['slug' => 'india']);
    $photo      = Tag::create(['name' => 'Photo', 'slug' => 'photo']);
    $draft      = Article::factory()->draft()->create();
    $published  = Article::factory()->published()->create();

    expect($categories->findBySlug('india')?->id)->toBe($india->id)
        ->and($categories->findBySlug('japan')?->id)->toBe($japan->id)
        ->and($tags->findBySlug('travel')?->id)->toBe($this->tag->id)
        ->and($tags->findBySlug('photo')?->id)->toBe($photo->id)
        ->and($articles->getPublished()->modelKeys())->toBe([$published->id])
        ->and($articles->getByStatus('draft')->modelKeys())->toBe([$draft->id])
        ->and($articles->findBySlug($published->slug)?->id)->toBe($published->id);
});
