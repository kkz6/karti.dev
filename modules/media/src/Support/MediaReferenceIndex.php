<?php

declare(strict_types=1);

namespace Modules\Media\Support;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Modules\Media\Models\MediaUrlHistory;
use RuntimeException;

final class MediaReferenceIndex
{
    /** @var array<string, array<int, true>> */
    private array $urls = [];

    /** @var list<string> */
    private array $patterns = [];

    private array $imageHosts;

    private array $ids;

    /** @param Collection<int, Media> $files */
    public function __construct(Collection $files)
    {
        $this->ids        = array_fill_keys($files->modelKeys(), true);
        $this->imageHosts = [parse_url(url('/'), PHP_URL_HOST), parse_url(Storage::disk('public')->url(''), PHP_URL_HOST)];

        foreach ($files as $file) {
            $this->indexUrl($file->getUrl(), $file->id);
            /** @var Media $variant */
            foreach ($file->variants as $variant) {
                $this->indexUrl($variant->getUrl(), $file->id);
            }
        }

        foreach (MediaUrlHistory::whereIn('media_id', array_keys($this->ids))->lazyById(100) as $alias) {
            $this->indexUrl(url($alias->path), $alias->media_id);
        }

        // Bound each compiled expression even when files have many variants or old paths.
        $alternatives = '';
        $urls         = array_keys($this->urls);
        // A filename can contain a space or comma after another file’s extension.
        usort($urls, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
        foreach ($urls as $url) {
            $quoted = preg_quote($url, '~');
            if ($alternatives !== '' && strlen($alternatives) + strlen($quoted) > 8192) {
                $this->addPattern($alternatives);
                $alternatives = '';
            }
            $alternatives .= ($alternatives === '' ? '' : '|').$quoted;
        }
        if ($alternatives !== '') {
            $this->addPattern($alternatives);
        }
    }

    private function indexUrl(string $url, int $id): void
    {
        $path    = parse_url($url, PHP_URL_PATH) ?: '';
        $encoded = implode('/', array_map('rawurlencode', explode('/', rawurldecode($path))));
        foreach (array_filter([$url, $path, preg_replace('~^https?:~', '', $url)]) as $form) {
            foreach ([$form, rawurldecode($form), str_replace($path, $encoded, $form)] as $key) {
                $this->urls[$key][$id] = true;
            }
        }
    }

    private function addPattern(string $alternatives): void
    {
        $this->patterns[] = '~(?<![\w:/.-])(?:'.$alternatives.')(?=$|[\s\x22\x27<>?#),])~u';
    }

    /** @return array<int, true> One entry per referenced file in this field. */
    public function matches(mixed $value): array
    {
        $found = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                $found += $this->matches($item);
            }

            return $found;
        }
        if (! is_string($value) || ! str_contains($value, '/') && ! str_contains($value, '&')) {
            return [];
        }

        $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        foreach ($this->patterns as $pattern) {
            if (preg_match_all($pattern, $value, $matches) === false) {
                throw new RuntimeException('Unable to verify media usage.');
            }
            foreach ($matches[0] as $url) {
                $found += $this->urls[$url];
            }
        }

        // Signed thumbnails also reference the original, even before generation.
        if (str_contains($value, '/media/images/')) {
            preg_match_all('~(?:https?://[^\s<>"\x27]+|(?<![\w:/.-])/media/images/[^\s<>"\x27]+)~', $value, $links);
            foreach ($links[0] as $link) {
                $host = parse_url($link, PHP_URL_HOST);
                if ((! $host || in_array($host, $this->imageHosts, true))
                    && preg_match('~^/media/images/(\d+)/~', parse_url($link, PHP_URL_PATH) ?: '', $id)
                    && isset($this->ids[$id[1]])) {
                    $found[$id[1]] = true;
                }
            }
        }

        return $found;
    }
}
