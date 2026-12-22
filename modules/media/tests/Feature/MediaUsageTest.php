<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Auth\Models\User;
use Modules\Billing\Actions\SaveInvoiceDraft;
use Modules\Billing\Models\Customer;
use Modules\Billing\Settings\BillingSettings;
use Modules\Blog\Database\Factories\ArticleFactory;
use Modules\Media\Models\Media;
use Modules\Media\Models\MediaUrlHistory;
use Modules\Media\Support\MediaUsage;
use Modules\Photography\Models\Photo;
use Modules\Projects\Models\Project;
use Modules\Settings\Settings\SiteSettings;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    config(['mediable.default_disk' => 'public', 'mediable.allowed_disks' => ['public']]);
    $this->actingAs(User::factory()->create());
});

function deletableMedia(string $name, string $directory = 'delete_test'): Media
{
    Storage::disk('public')->put($directory.'/'.$name.'.jpg', 'original-'.$name);

    return Media::withoutEvents(fn () => Media::forceCreate([
        'disk'      => 'public', 'directory' => $directory, 'filename' => $name, 'extension' => 'jpg',
        'mime_type' => 'image/jpeg', 'aggregate_type' => 'image', 'size' => 10,
    ]));
}

it('reports gallery attachments and featured images with working editor links', function () {
    $media   = deletableMedia('used');
    $gallery = Photo::create(['title' => 'Japan', 'slug' => 'japan']);
    $gallery->syncMedia([$media->id], 'gallery');
    $gallery->syncMedia([$media->id], 'cover');
    $article  = ArticleFactory::new()->create(['featured_image' => $media->id]);
    $response = $this->getJson(route('media.usage', ['media_ids' => [$media->id]]))
        ->assertOk()->assertJsonCount(3, 'assets.0.usages');
    $usages = collect($response->json('assets.0.usages'));
    expect($usages->pluck('field')->all())->toEqualCanonicalizing(['Gallery', 'Cover', 'Featured image'])
        ->and($usages->last()['url'])->toBe(route('admin.blog.edit', $article->id));
    $this->deleteJson(route('media.destroy', $media->id))->assertConflict();
    expect($media->fresh())->not->toBeNull()
        ->and($gallery->fresh()->images->pluck('id')->all())->toBe([$media->id]);
    Storage::disk('public')->assertExists($media->getDiskPath());
});

it('checks content nested image arrays SEO and site settings including trash', function () {
    $media   = deletableMedia('embedded');
    $url     = $media->getUrl();
    $article = ArticleFactory::new()->create(['content' => '<img src="'.$url.'?v=1">']);
    $article->delete();
    Project::create(['title' => 'Project', 'slug' => 'project', 'description' => 'Example', 'images' => [['image' => $url]]]);
    $article->seo()->create(['image' => $url, 'schema' => ['image' => ['url' => $url]]]);
    $settings          = app(SiteSettings::class);
    $settings->favicon = parse_url($url, PHP_URL_PATH);
    $settings->save();
    $usages = collect(app(MediaUsage::class)->forMedia($media)['usages']);
    expect($usages)->toHaveCount(5)
        ->and($usages->firstWhere('type', 'Article (trash)')['url'])->toBeNull()
        ->and($usages->pluck('field')->all())->toContain('Images', 'Image', 'Schema', 'Favicon');
});

it('recognizes encoded paths aliases generated variants and signed thumbnails', function (string $reference) {
    $media   = deletableMedia('my photo');
    $variant = deletableMedia('preview', 'conversions/'.$media->id);
    $variant->forceFill(['original_media_id' => $media->id, 'variant_name' => 'thumb'])->saveQuietly();
    MediaUrlHistory::create(['media_id' => $media->id, 'path' => '/storage/old/photo.jpg', 'path_hash' => hash('sha256', '/storage/old/photo.jpg')]);
    $url = match ($reference) {
        'encoded'         => '/storage/delete_test/my%20photo.jpg',
        'alias'           => '/storage/old/photo.jpg',
        'variant'         => $variant->getUrl(),
        'signed'          => url('/media/images/'.$media->id.'/thumb').'?signature=test',
        'relative signed' => '/media/images/'.$media->id.'/thumb?signature=test',
    };
    ArticleFactory::new()->create(['content' => '<img src="'.$url.'">']);
    expect(app(MediaUsage::class)->forMedia($media)['usages'])->toHaveCount(1);
})->with(['encoded', 'alias', 'variant', 'signed', 'relative signed']);

it('does not confuse external URLs or filename prefixes with usage', function () {
    $media = deletableMedia('unused');
    ArticleFactory::new()->create(['content' => '<img src="https://external.test/storage/delete_test/unused.jpg"><img src="'.$media->getUrl().'.backup"><img src="https://external.test/media/images/'.$media->id.'/thumb">']);
    expect(app(MediaUsage::class)->forMedia($media)['usages'])->toBe([]);
});

it('deletes only unused files in a mixed batch and cleans up their variants and history', function () {
    $used    = deletableMedia('used');
    $unused  = deletableMedia('unused');
    $variant = deletableMedia('thumb', 'conversions/'.$unused->id);
    $variant->forceFill(['original_media_id' => $unused->id, 'variant_name' => 'thumb'])->saveQuietly();
    MediaUrlHistory::create(['media_id' => $unused->id, 'path' => '/storage/old/unused.jpg', 'path_hash' => hash('sha256', '/storage/old/unused.jpg')]);
    $gallery = Photo::create(['title' => 'Japan', 'slug' => 'japan']);
    $gallery->syncMedia([$used->id], 'gallery');
    $this->postJson(route('media.delete-unused'), ['media_ids' => [$used->id, $unused->id]])
        ->assertOk()->assertJsonPath('deleted_ids', [(string) $unused->id])
        ->assertJsonPath('kept.0.id', (string) $used->id)->assertJsonPath('errors', []);
    expect($used->fresh())->not->toBeNull()
        ->and($unused->fresh())->toBeNull()
        ->and($variant->fresh())->toBeNull()
        ->and($gallery->fresh()->images->pluck('id')->all())->toBe([$used->id]);
    Storage::disk('public')->assertExists($used->getDiskPath());
    Storage::disk('public')->assertMissing([$unused->getDiskPath(), $variant->getDiskPath()]);
    $this->assertDatabaseMissing('media_url_histories', ['media_id' => $unused->id]);
});

it('rechecks usage at deletion even after an unused preflight result', function () {
    $media = deletableMedia('new-use');
    $this->getJson(route('media.usage', ['media_ids' => [$media->id]]))->assertJsonPath('assets.0.usages', []);
    ArticleFactory::new()->create(['featured_image' => $media->id]);
    $this->postJson(route('media.delete-unused'), ['media_ids' => [$media->id]])->assertOk()
        ->assertJsonPath('deleted_ids', [])->assertJsonCount(1, 'kept');
    Storage::disk('public')->assertExists($media->getDiskPath());
});

it('keeps files when usage checking fails and reports successful deletions separately', function () {
    $failed = deletableMedia('failed');
    $unused = deletableMedia('unused');
    $this->mock(MediaUsage::class, function ($mock) use ($failed, $unused) {
        $mock->shouldReceive('forBatch')->once()->andThrow(new RuntimeException('Batch unavailable'));
        $mock->shouldReceive('forMedia')->withArgs(fn ($file) => $file->id === $failed->id)->andThrow(new RuntimeException('Usage check unavailable'));
        $mock->shouldReceive('forMedia')->withArgs(fn ($file) => $file->id === $unused->id)->andReturn(['id' => (string) $unused->id, 'title' => 'Unused', 'usages' => []]);
    });
    $this->postJson(route('media.delete-unused'), ['media_ids' => [$failed->id, $unused->id]])->assertOk()
        ->assertJsonPath('deleted_ids', [(string) $unused->id])->assertJsonPath('errors.0.id', (string) $failed->id);
    Storage::disk('public')->assertExists($failed->getDiskPath());
    expect($failed->fresh())->not->toBeNull();
});

it('checks the last batch of a folder before deleting any file', function () {
    $unused = deletableMedia('unused');
    foreach (range(1, 99) as $index) {
        deletableMedia('batch-'.$index);
    }
    $used   = deletableMedia('used', 'delete_test/nested');
    ArticleFactory::new()->create(['featured_image' => $used->id]);
    $this->deleteJson(route('media-manager.destroy'), ['path' => 'delete_test'])->assertConflict();
    Storage::disk('public')->assertExists([$unused->getDiskPath(), $used->getDiskPath()]);
});

it('handles literal folder underscores and removes unused variants using model events', function () {
    $original = deletableMedia('unused');
    $variant  = deletableMedia('preview', 'conversions/'.$original->id);
    $variant->forceFill(['original_media_id' => $original->id, 'variant_name' => 'thumb'])->saveQuietly();
    $other = deletableMedia('other', 'deleteXtest');
    $this->deleteJson(route('media-manager.destroy'), ['path' => 'delete_test'])->assertOk();
    expect($original->fresh())->toBeNull()->and($variant->fresh())->toBeNull()->and($other->fresh())->not->toBeNull();
    Storage::disk('public')->assertMissing($variant->getDiskPath());
    Storage::disk('public')->assertExists($other->getDiskPath());
});

it('validates delete targets and requires authentication for usage and bulk deletion', function () {
    $media   = deletableMedia('original');
    $variant = deletableMedia('variant');
    $variant->forceFill(['original_media_id' => $media->id])->saveQuietly();
    $this->deleteJson(route('media.destroy', $variant->id))->assertUnprocessable();
    $this->postJson(route('media.delete-unused'), ['media_ids' => [$media->id, $variant->id]])->assertUnprocessable();
    $this->postJson(route('media.delete-unused'), ['media_ids' => [$media->id, $media->id]])->assertUnprocessable();
    $this->deleteJson(route('media-manager.destroy'), ['path' => '/'])->assertUnprocessable();
    $this->deleteJson(route('media-manager.destroy'), ['path' => '../outside'])->assertUnprocessable();
    auth()->logout();
    $this->getJson(route('media.usage', ['media_ids' => [$media->id]]))->assertUnauthorized();
    $this->postJson(route('media.delete-unused'), ['media_ids' => [$media->id]])->assertUnauthorized();
});

it('checks one or one hundred selected files without adding a query per file', function () {
    $ids     = collect(range(1, 100))->map(fn ($i) => deletableMedia('sample-'.$i)->id)->all();
    $measure = function (array $selection): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $response = $this->getJson(route('media.usage', ['media_ids' => $selection]))
                ->assertOk()->assertJsonCount(count($selection), 'assets');
            $count = count(DB::getQueryLog());
            foreach ($response->json('assets') as $asset) {
                expect($asset['usages'])->toBeEmpty();
            }

            return $count;
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    };

    $measure([$ids[0]]);
    $one = $measure([$ids[0]]);
    $all = $measure($ids);
    expect($all)->toBe($one);
});

it('assigns mixed references to the right files across content chunks and rejects stale selections', function () {
    $first     = deletableMedia('first');
    $second    = deletableMedia('second');
    $unrelated = deletableMedia('other');
    $alias     = '/storage/old/cover.jpg';
    MediaUrlHistory::create(['media_id' => $first->id, 'path' => $alias, 'path_hash' => hash('sha256', $alias)]);
    $variant = deletableMedia('thumb', 'conversions/'.$second->id);
    $variant->forceFill(['original_media_id' => $second->id, 'variant_name' => 'thumb'])->saveQuietly();
    $gallery = Photo::create(['title' => 'Archived', 'slug' => 'archived']);
    $gallery->attachMedia($second->id, 'cover');
    $gallery->delete();
    DB::table('articles')->insert(array_map(fn ($i) => ['title' => 'Old', 'slug' => 'old-'.$i, 'content' => 'Old'], range(1, 100)));
    $article = ArticleFactory::new()->create([
        'content'        => '<img src="'.$alias.'"><img src="'.$first->getUrl().'"><img src="'.$variant->getUrl().'">',
        'featured_image' => $second->id,
    ]);
    $article->seo()->create(['schema' => ['image' => ['url' => '/media/images/'.$first->id.'/card?signature=value']]]);

    $ids    = [$first->id, $second->id, $unrelated->id];
    $assets = collect($this->getJson(route('media.usage', ['media_ids' => $ids]))->assertOk()->json('assets'))->keyBy('id');
    expect(array_column($assets[$first->id]['usages'], 'field'))->toEqualCanonicalizing(['Content', 'Schema'])
        ->and(array_column($assets[$second->id]['usages'], 'field'))->toEqualCanonicalizing(['Content', 'Cover', 'Featured image'])
        ->and($assets[$second->id]['usages'][0]['type'])->toBe('Gallery (trash)')
        ->and($assets[$second->id]['usages'][0]['url'])->toBeNull()
        ->and($assets[$unrelated->id]['usages'])->toBeEmpty();

    $this->postJson(route('media.delete-unused'), ['media_ids' => [...$ids, 999999]])->assertUnprocessable();
    expect($unrelated->fresh())->not->toBeNull();
    $this->postJson(route('media.delete-unused'), ['media_ids' => $ids])
        ->assertOk()->assertJsonCount(2, 'kept')->assertJsonPath('deleted_ids', [(string) $unrelated->id]);
});

it('protects historical invoice logos separately from current branding and signatures', function () {
    $original  = deletableMedia('old-logo');
    $next      = deletableMedia('current-logo');
    $signature = deletableMedia('signature');
    $settings  = app(BillingSettings::class);
    $settings->fill(['logo_media_id' => $original->id])->save();
    $invoice = app(SaveInvoiceDraft::class)->handle([
        'customer_id'  => Customer::factory()->create()->id,
        'invoice_date' => '2026-01-01', 'currency' => 'INR', 'discount_mode' => 'none', 'discount_value' => '0',
        'items'        => [['key' => (string) Str::uuid(), 'description' => 'Work', 'unit' => 'hour', 'quantity' => '1', 'rate' => '100', 'taxes' => []]],
    ]);
    $settings->fill(['logo_media_id' => $next->id, 'signature_media_id' => $signature->id])->save();

    $response = $this->postJson(route('media.delete-unused'), ['media_ids' => [$original->id, $next->id, $signature->id]])
        ->assertOk()->assertJsonCount(3, 'kept')->assertJsonPath('deleted_ids', []);
    $kept = collect($response->json('kept'))->keyBy('id');
    expect($kept[$original->id]['usages'][0]['url'])->toBe(route('admin.invoices.show', $invoice))
        ->and($kept[$next->id]['usages'][0]['field'])->toBe('Logo')
        ->and($kept[$signature->id]['usages'][0]['field'])->toBe('Signature');
});

it('streams the original download from its own disk even if another disk has the same path', function () {
    Storage::fake('local');
    config(['filesystems.default' => 'local']);
    $media = deletableMedia('asset');
    Storage::disk('local')->put($media->getDiskPath(), 'other');
    $url      = route('media.download', $media->id);
    $response = $this->get($url)->assertOk()->assertDownload('asset.jpg')->assertHeader('Content-Type', 'image/jpeg');
    expect($response->streamedContent())->toBe('original-asset');

    Storage::disk('public')->delete($media->getDiskPath());
    $this->get($url)->assertNotFound();
});

it('protects referenced files with names that start with another complete filename', function () {
    $short = deletableMedia('group');
    $long  = deletableMedia('group.jpg extra');
    ArticleFactory::new()->create(['content' => '<img src="'.rawurldecode($long->getUrl()).'">']);
    $this->postJson(route('media.delete-unused'), ['media_ids' => [$short->id, $long->id]])
        ->assertOk()->assertJsonPath('kept.0.id', (string) $long->id);
    Storage::disk('public')->assertExists($long->getDiskPath());
});
