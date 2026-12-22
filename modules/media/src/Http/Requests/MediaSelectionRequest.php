<?php

declare(strict_types=1);

namespace Modules\Media\Http\Requests;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Modules\Media\Models\Media;

final class MediaSelectionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'media_ids'   => ['required', 'array', 'min:1', 'max:100'],
            'media_ids.*' => ['required', 'integer', 'distinct'],
        ];
    }

    /** @return Collection<int, Media> */
    public function selection(): Collection
    {
        $ids   = $this->validated('media_ids');
        $files = Media::whereKey($ids)->with('variants')->get();
        if ($files->count() !== count($ids)) {
            throw ValidationException::withMessages(['media_ids' => 'Some of the selected files no longer exist. Refresh the selection.']);
        }

        return $files;
    }
}
