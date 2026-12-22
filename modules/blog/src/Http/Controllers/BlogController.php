<?php

declare(strict_types=1);

namespace Modules\Blog\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Analytics\Services\ContentTraffic;
use Modules\Blog\Actions\SaveArticle;
use Modules\Blog\DTO\ArticleData;
use Modules\Blog\Interfaces\ArticleServiceInterface;
use Modules\Blog\Interfaces\CategoryServiceInterface;
use Modules\Blog\Interfaces\TagServiceInterface;
use Modules\Blog\Models\Category;
use Modules\Blog\Models\Tag;
use Modules\Blog\Tables\Articles;
use Modules\Shared\Http\Controllers\BaseController;

class BlogController extends BaseController
{
    public function __construct(
        private readonly ArticleServiceInterface $articleService,
        private readonly CategoryServiceInterface $categoryService,
        private readonly TagServiceInterface $tagService,
    ) {}

    /**
     * Display a listing of articles.
     */
    public function index(Request $request): Response
    {
        $categories = Category::all(['id', 'name', 'slug']);
        $tags       = Tag::all(['id', 'name', 'slug']);

        return Inertia::render('blog::index', [
            'articles'     => Articles::make(),
            'localTraffic' => app(ContentTraffic::class)->forPage('/articles', 'Articles page'),
            'categories'   => $categories,
            'tags'         => $tags,
            'filters'      => $request->only(['search', 'category', 'status']),
        ]);
    }

    /**
     * Show the form for creating a new article.
     */
    public function create(): Response
    {
        $categories = $this->categoryService->all(['id', 'name', 'slug']);
        $tags       = $this->tagService->all(['id', 'name', 'slug']);

        return Inertia::render('blog::create', [
            'categories' => $categories,
            'tags'       => $tags,
        ]);
    }

    /**
     * Store a newly created article in storage.
     */
    public function store(ArticleData $dto, Request $request, SaveArticle $save): RedirectResponse
    {
        $article = $save->handle($dto, $request->user());

        return redirect()
            ->route('admin.blog.edit', $article->id)
            ->with('success', 'Article created successfully.');
    }

    /**
     * Show the form for editing the specified article.
     */
    public function edit(int|string $article): Response
    {
        $article = $this->articleService->findOrFail($article);
        $article->load(['category', 'tags', 'seo', 'featuredImageMedia']);

        $categories = $this->categoryService->all(['id', 'name', 'slug']);
        $tags       = $this->tagService->all(['id', 'name', 'slug']);

        return Inertia::render('blog::edit', [
            'localTraffic' => app(ContentTraffic::class)->forContent('article', $article),
            'article'      => $article,
            'categories'   => $categories,
            'tags'         => $tags,
        ]);
    }

    /**
     * Update the specified article in storage.
     */
    public function update(ArticleData $dto, Request $request, SaveArticle $save, string $article): RedirectResponse
    {
        $saved = $save->handle($dto, $request->user(), identifier: $article);

        return redirect()
            ->route('admin.blog.edit', $saved->id)
            ->with('success', 'Article updated successfully.');
    }

    /**
     * Remove the specified article from storage.
     */
    public function destroy(string $article): RedirectResponse
    {
        $article = $this->articleService->findOrFail($article);
        $this->articleService->delete($article->getKey());

        return redirect()
            ->route('admin.blog.index')
            ->with('success', 'Article deleted successfully.');
    }
}
