<?php

declare(strict_types=1);

namespace Modules\Media\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Modules\Media\Support\ResponsiveImages;

/** @mixin Media */
class MediaResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $fullFilename = $this->filename.'.'.$this->extension;
        $fullPath     = $this->directory ? $this->directory.'/'.$fullFilename : $fullFilename;

        $url     = Storage::disk($this->disk)->url($fullPath);
        $private = $this->disk === 'local' && config('filesystems.disks.local.visibility') !== 'public';
        $preview = $private ? route('media.download', $this->id) : $url;

        return [
            'id'                => (string) $this->id,
            'disk'              => $this->disk,
            'directory'         => $this->directory,
            'filename'          => $this->filename,
            'title'             => $this->title ?? $this->filename,
            'alt'               => $this->alt,
            'extension'         => $this->extension,
            'mime_type'         => $this->mime_type,
            'aggregate_type'    => $this->aggregate_type,
            'size'              => $this->size,
            'variant_name'      => $this->variant_name,
            'original_media_id' => $this->original_media_id,
            'created_at'        => $this->created_at->toISOString(),
            'updated_at'        => $this->updated_at->toISOString(),
            'credit'            => $this->credit,
            'caption'           => $this->caption,
            'focus'             => $this->focus,
            'container_id'      => $this->disk,
            'is_image'          => $this->aggregate_type === 'image',
            'is_audio'          => $this->aggregate_type === 'audio',
            'is_video'          => $this->aggregate_type === 'video',
            'url'               => $url,
            'thumbnail_url'     => $this->getThumbnailUrl(),
            'image_urls'        => $this->aggregate_type === 'image'
                ? collect(app(ResponsiveImages::class)->presets())
                    ->mapWithKeys(fn ($preset) => [$preset['name'] => $this->resource->imageUrl($preset['name'])])->all()
                : [],
            'preview'        => $this->aggregate_type === 'image' ? $preview : null,
            'path'           => $fullPath,
            'formatted_size' => $this->getFormattedSize(),
            'dimensions'     => isset($this->custom_properties['width'], $this->custom_properties['height'])
                ? ['width' => $this->custom_properties['width'], 'height' => $this->custom_properties['height']]
                : null,
            'photo_metadata' => $this->when($request->user() !== null, $this->custom_properties['photo_metadata'] ?? null),
        ];
    }

    protected function getThumbnailUrl(): ?string
    {
        if ($this->aggregate_type !== 'image') {
            return null;
        }

        return $this->resource->imageUrl('thumb');
    }

    protected function getFormattedSize(): string
    {
        $bytes = $this->size;
        if ($bytes === 0) {
            return '0 Bytes';
        }

        $k     = 1024;
        $sizes = ['Bytes', 'KB', 'MB', 'GB'];
        $i     = floor(log($bytes) / log($k));

        return round($bytes / pow($k, $i), 2).' '.$sizes[$i];
    }
}
