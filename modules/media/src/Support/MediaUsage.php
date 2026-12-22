<?php

declare(strict_types=1);

namespace Modules\Media\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Settings\BillingSettings;
use Modules\Blog\Models\Article;
use Modules\Media\Models\Media;
use Modules\Photography\Models\Photo;
use Modules\Projects\Models\Project;
use Modules\Seo\Models\Seo;
use Modules\Settings\Models\SiteSetting;
use Modules\Settings\Settings\SiteSettings;
use Modules\Speaking\Models\SpeakingEvent;
use Modules\Tools\Models\Tool;

class MediaUsage
{
    private const SOURCES = [
        Article::class       => ['Article', 'admin.blog.edit', ['content', 'featured_image']],
        Photo::class         => ['Gallery', 'admin.photography.edit', ['description']],
        Project::class       => ['Project', 'admin.projects.edit', ['description', 'featured_image', 'images']],
        Tool::class          => ['Tool', 'admin.tools.edit', ['description', 'image']],
        SpeakingEvent::class => ['Speaking event', 'admin.speaking.edit', ['description']],
        Seo::class           => ['SEO', null, ['image', 'schema']],
        SiteSetting::class   => ['Site setting', null, ['value']],
    ];

    public function forMedia(Media $media): array
    {
        return $this->forBatch(new Collection([$media]))[$media->id];
    }

    /**
     * Scan each source once per selection. Never reuse a preview when deleting.
     *
     * @param Collection<int, Media> $files
     *
     * @return array<int, array{id: string, title: string, usages: list<array>}>
     */
    public function forBatch(Collection $files): array
    {
        if ($files->isEmpty()) {
            return [];
        }

        $files->loadMissing('variants');
        $index   = new MediaReferenceIndex($files);
        $results = [];
        foreach ($files as $file) {
            $results[$file->id] = ['id' => (string) $file->id, 'title' => $file->title ?: $file->filename, 'usages' => []];
        }
        $add = static function (int $id, string $type, string $title, string $field, ?string $url = null) use (&$results): void {
            $results[$id]['usages'][] = compact('type', 'title', 'field', 'url');
        };

        $this->attachments($files->modelKeys(), $add);
        $this->content($index, $files->modelKeys(), $add);
        $this->billing($files, $add);

        return $results;
    }

    private function attachments(array $ids, callable $add): void
    {
        $galleryTypes = [Photo::class, (new Photo)->getMorphClass()];
        DB::table('mediables')->whereIn('media_id', $ids)->orderBy('media_id')->orderBy('mediable_type')
            ->orderBy('mediable_id')->orderBy('tag')->chunk(100, function ($pivots) use ($galleryTypes, $add) {
                $galleryIds = $pivots->whereIn('mediable_type', $galleryTypes)->pluck('mediable_id');
                $galleries  = Photo::withoutGlobalScopes()->whereKey($galleryIds)
                    ->get(['id', 'title', 'deleted_at'])->keyBy('id');

                foreach ($pivots as $pivot) {
                    if (! in_array($pivot->mediable_type, $galleryTypes, true)) {
                        $add($pivot->media_id, 'Content attachment', 'Entry #'.$pivot->mediable_id, $pivot->tag);
                    } elseif ($photo = $galleries->get($pivot->mediable_id)) {
                        $add($pivot->media_id, 'Gallery'.($photo->deleted_at ? ' (trash)' : ''), $photo->title, ucfirst($pivot->tag), $photo->deleted_at ? null : route('admin.photography.edit', $photo->id));
                    }
                }
            });
    }

    private function content(MediaReferenceIndex $index, array $ids, callable $add): void
    {
        $selected = array_fill_keys($ids, true);
        foreach (self::SOURCES as $model => [$type, , $fields]) {
            // Include drafts and trashed content so restoring an entry cannot break images.
            $query = $model::withoutGlobalScopes();
            if ($model === Seo::class) {
                $query->with('seoable');
            }

            foreach ($query->lazyById(100) as $record) {
                foreach ($fields as $field) {
                    $value   = $record->$field;
                    $matches = $index->matches($value);
                    if ($record instanceof Article && $field === 'featured_image' && isset($selected[$value])) {
                        $matches[$value] = true;
                    }
                    if (! $matches) {
                        continue;
                    }

                    $owner = $record instanceof Seo ? $record->seoable : $record;
                    $title = $owner?->getAttribute('title') ?: ($record->key ?: 'Entry #'.$record->id);
                    $url   = $owner ? $this->editUrl($owner) : null;
                    foreach (array_keys($matches) as $id) {
                        $add($id, $type.($record->deleted_at ? ' (trash)' : ''), $title, ucfirst(str_replace('_', ' ', $field)), $url);
                    }
                }
            }
        }

        $settings = app(SiteSettings::class);
        foreach (['favicon', 'image'] as $field) {
            foreach (array_keys($index->matches($settings->$field)) as $id) {
                $add($id, 'Site settings', 'Site identity', ucfirst($field), route('admin.settings.edit'));
            }
        }
    }

    private function editUrl(Model $owner): ?string
    {
        $route = self::SOURCES[$owner::class][1] ?? null;

        return $route && ! $owner->getAttribute('deleted_at') ? route($route, $owner instanceof Article ? $owner->id : $owner) : null;
    }

    /** @param Collection<int, Media> $files */
    private function billing(Collection $files, callable $add): void
    {
        $settings = app(BillingSettings::class);
        $byLogo   = [];
        foreach ($files as $file) {
            $ids = array_filter([$file->id, $file->original_media_id]);
            foreach ($ids as $id) {
                $byLogo[$id][] = $file->id;
            }
            if (in_array($settings->logo_media_id, $ids, true)) {
                $add($file->id, 'Billing settings', 'Invoice branding', 'Logo', route('admin.settings.billing.edit'));
            }
            if (in_array($settings->signature_media_id, $ids, true)) {
                $add($file->id, 'Billing settings', 'Invoice branding', 'Signature', route('admin.settings.billing.edit', ['section' => 'invoices']));
            }
        }

        if (Schema::hasTable('billing_invoices')) {
            $invoices = Invoice::whereIn('seller_snapshot->logo_media_id', array_keys($byLogo))
                ->select(['id', 'formatted_number', 'seller_snapshot->logo_media_id as logo_id']);
            foreach ($invoices->lazyById(100) as $invoice) {
                foreach ($byLogo[$invoice->getAttribute('logo_id')] as $fileId) {
                    $add($fileId, 'Invoice', $invoice->formatted_number ?: 'Draft #'.$invoice->id, 'Logo', route('admin.invoices.show', $invoice));
                }
            }
        }
    }
}
