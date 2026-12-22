<?php

declare(strict_types=1);

namespace Modules\Blog\Actions;

use Illuminate\Support\Facades\DB;
use Modules\Auth\Models\User;
use Modules\Blog\DTO\ArticleData;
use Modules\Blog\Models\Article;

final class SaveArticle
{
    public function handle(ArticleData $data, User $actor, ?string $identifier = null): Article
    {
        return DB::transaction(function () use ($data, $actor, $identifier) {
            if ($identifier === null) {
                $article          = new Article;
                $article->user_id = $actor->id;
            } else {
                $article = Article::where(ctype_digit($identifier) ? 'id' : 'slug', $identifier)
                    ->lockForUpdate()->firstOrFail();
            }

            $image = $data->featured_image[0] ?? null;
            $article->fill([
                'title'          => $data->title,
                'slug'           => $data->slug,
                'content'        => $data->content,
                'excerpt'        => $data->excerpt,
                'category_id'    => $data->category_id,
                'featured_image' => is_numeric($image) ? (int) $image : ($image ?: null),
                'status'         => $data->status,
                'published_at'   => $data->status === 'published' ? ($data->published_at ?? now()) : null,
            ])->save();

            if ($data->tags !== null) {
                $article->tags()->sync($data->tags);
            }
            if ($data->seo) {
                $article->updateSeo($data->seo);
            }

            return $article;
        });
    }
}
