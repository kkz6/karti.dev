<?php

declare(strict_types=1);

namespace Modules\Media\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use League\Flysystem\FilesystemException;
use Modules\Media\Exceptions\MediaManagerException;
use Modules\Media\Exceptions\MediaMoveException;
use Modules\Media\Models\Media;
use Modules\Media\Support\MediaDirectories;
use Modules\Media\Support\MediaManager;
use Modules\Media\Support\MediaUsage;

readonly class MediaManagerController
{
    public function __construct(protected MediaManager $manager) {}

    public function index()
    {
        return Inertia::render('media::index');
    }

    /**
     * Create a folder on disk with the given name
     *
     * @throws MediaManagerException
     */
    public function create(Request $request)
    {
        $data     = $request->validate([
            'path' => ['required', 'string', 'max:1024'],
            'disk' => ['sometimes', 'string', Rule::in(config('mediable.allowed_disks', ['public']))],
        ]);
        $path     = trim($data['path'], '/');
        $segments = explode('/', $path);
        abort_if($path === '' || preg_match('/[\\\\\x00-\x1F]/', $path)
            || array_intersect($segments, ['', '.', '..']) || $segments[0] === 'conversions'
            || trim(basename($path)) !== basename($path), 422, 'Enter a valid folder name inside the media library.');

        // Use the same disk as the media listing, not an unrelated default filesystem.
        $disk    = $data['disk'] ?? config('mediable.default_disk');
        $storage = Storage::disk($disk);
        $parent  = dirname($path) === '.' ? '' : dirname($path);
        app(MediaDirectories::class)->validate($disk, $parent);
        abort_if($storage->exists($path), 409, 'A file or folder with this name already exists here.');
        try {
            $created = $storage->makeDirectory($path) && $storage->directoryExists($path);
        } catch (FilesystemException $exception) {
            report($exception);
            $created = false;
        }
        abort_unless($created, 503, 'Could not create the folder. Check storage permissions and try again.');
        $this->invalidateFolderCache($path);

        return response([
            'success' => true,
            'path'    => $path,
            'disk'    => $disk,
        ]);
    }

    /**
     * Move an entire directory, and it's contained media to another folder. Supports renaming folders as well.
     *
     * Note: An edge case bug exists where if you move a folder from the root, which contains folders with the
     * containing folder's name as substrings for those folders, the action of moving will also rename those subfolders
     * resulting faulty move results
     **
     * @throws MediaManagerException|MediaMoveException
     */
    public function update(Request $request)
    {
        $source      = $this->manager->verifyDirectory($request->source);
        $destination = trim($request->destination, '/');

        if (str_starts_with($destination, $source)) {
            throw MediaManagerException::cannotMoveDirectoryToDestination($source, $destination);
        }

        $container = collect(explode('/', $source))->last();
        $rename    = $request->rename ?? $container;
        $destination .= '/'.$rename;

        if (Storage::exists($destination)) {
            throw MediaManagerException::directoryAlreadyExists($destination);
        }

        $moved = collect();

        // get a list of directories that need to be created in the destination directory
        $directories            = Storage::allDirectories($source);
        $destinationDirectories = array_map(function ($directory) use ($source, $destination) {
            return $destination.str_replace($source, '', $directory);
        }, $directories);
        array_unshift($destinationDirectories, $destination);

        // check if a directory with the same name as root already exists in the destination directory
        if (Storage::exists($destinationDirectories[0])) {
            throw MediaManagerException::directoryAlreadyExists($destinationDirectories[0]);
        }

        // create directories in the destination directory
        foreach ($destinationDirectories as $destinationDirectory) {
            Storage::makeDirectory($destinationDirectory);
        }

        // get list of files that need to be moved
        $files = Media::where('disk', config('mediable.default_disk'))->where(function (Builder $q) use ($source) {
            $source = str_replace(['%', '_'], ['\%', '\_'], $source);
            $q->where('directory', $source);
            $q->orWhere('directory', 'like', $source.'/%');
        })->get();

        if ($files->count() > 0) {
            $files->each(function ($media) use ($source, $destination, $moved) {
                $directory = trim(str_replace($source, $destination, $media->directory), '/');
                $media->move($directory);
                $moved[] = $media->fresh();
            });
        }

        Storage::deleteDirectory($source);
        $this->invalidateFolderCache($source);
        $this->invalidateFolderCache($destination);

        return response([
            'success' => true,
            'media'   => $moved,
        ]);
    }

    /**
     * Delete the specified folder from the disk, along with its entries in Media
     *
     * @throws MediaManagerException
     */
    public function destroy(Request $request): JsonResponse|Response
    {
        $request->validate(['path' => ['required', 'string']]);
        $disk = config('mediable.default_disk');
        $path = app(MediaDirectories::class)->validate($disk, $request->path);
        abort_if($path === '', 422, 'The media library root cannot be deleted.');
        $parent = dirname($path) === '.' ? '/' : dirname($path);
        $files  = Media::where('disk', $disk)->where(function (Builder $q) use ($path) {
            $q->where('directory', $path);
            $q->orWhereRaw("directory LIKE ? ESCAPE '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $path).'/%']);
        });
        $usage = app(MediaUsage::class);

        // Check the complete folder before the first delete. Only remove checked entries.
        $checked = [];
        $safe    = (clone $files)->with('variants')->chunkById(100, function ($batch) use ($usage, &$checked) {
            foreach ($usage->forBatch($batch) as $file) {
                if ($file['usages']) {
                    return false;
                }
                $checked[] = $file['id'];
            }

            return true;
        });
        if (! $safe) {
            return response()->json(['message' => 'This folder contains files that are still in use. Open the folder and delete unused files, or remove their references first.'], 409);
        }

        // Model events remove generated previews and URL history too.
        foreach (array_chunk($checked, 100) as $ids) {
            foreach ((clone $files)->whereKey($ids)->get() as $file) {
                $file->delete();
            }
        }
        if ($files->exists()) {
            return response()->json(['message' => 'The folder contents changed. Review the remaining files before deleting the folder.'], 409);
        }
        Storage::disk($disk)->deleteDirectory($path);
        $this->invalidateFolderCache($path);

        return response(['success' => true, 'parentFolder' => $parent]);
    }

    private function invalidateFolderCache($path)
    {
        $key = explode('/', $path);
        array_pop($key);
        $key = trim('root.'.implode('.', $key), "\.");

        Cache::forget("media.manager.folders.{$key}");
    }
}
