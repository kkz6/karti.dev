<?php

declare(strict_types=1);

namespace Modules\Blog\Repositories;

use Illuminate\Database\Eloquent\Collection;
use Modules\Blog\Interfaces\ArticleRepositoryInterface;
use Modules\Blog\Models\Article;
use Modules\Shared\Repositories\Base\Concretes\QueryableRepository;

/**
 * @extends QueryableRepository<Article>
 */
class ArticleRepository extends QueryableRepository implements ArticleRepositoryInterface
{
    public function getModelClass(): string
    {
        return Article::class;
    }

    public function getPublished(): Collection
    {
        return (clone $this->model)
            ->published()
            ->with(['category', 'tags'])
            ->latest('published_at')
            ->get();
    }

    public function getByCategory(int $categoryId): Collection
    {
        return (clone $this->model)
            ->where('category_id', $categoryId)
            ->with(['category', 'tags'])
            ->latest('published_at')
            ->get();
    }

    public function getByStatus(string $status): Collection
    {
        return (clone $this->model)
            ->where('status', $status)
            ->with(['category', 'tags'])
            ->latest('created_at')
            ->get();
    }

    public function getFeatured(): Collection
    {
        return (clone $this->model)
            ->whereNotNull('featured_image')
            ->published()
            ->with(['category', 'tags'])
            ->latest('published_at')
            ->get();
    }

    public function findBySlug(string $slug): ?Article
    {
        return (clone $this->model)
            ->where('slug', $slug)
            ->with(['category', 'tags', 'user'])
            ->first();
    }

    public function updateByModel(Article $article, array $data): Article
    {
        $article->update($data);

        return $article->fresh(['category', 'tags']);
    }

    public function update(string|int $id, array $payload): bool
    {
        // Save through the model so date casts and mutators also run on updates.
        return $this->findOrFail($id)->update($payload);
    }
}
