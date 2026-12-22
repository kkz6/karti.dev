<?php

declare(strict_types=1);

namespace Modules\Analytics\Services;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Modules\Analytics\Models\PageView;
use Modules\Blog\Models\Article;
use Modules\Frontend\Models\ConsultationBooking;
use Modules\Frontend\Models\ContactSubmission;
use Modules\Frontend\Models\NewsletterSubscriber;
use Modules\Media\Models\Media;
use Modules\Photography\Models\Photo;
use Modules\Projects\Models\Project;

class DashboardOverview
{
    public function __construct(private readonly TrafficReport $trafficReport) {}

    public function get(int $days = 30): array
    {
        $today         = now('UTC')->startOfDay();
        $currentStart  = $today->copy()->subDays($days - 1);
        $previousStart = $currentStart->copy()->subDays($days);
        $previousEnd   = $currentStart->copy()->subDay();
        $traffic       = $this->trafficReport->get($days, includeBreakdowns: false);
        $previous      = PageView::query()
            ->whereBetween('viewed_on', [$previousStart->toDateString(), $previousEnd->toDateString()])
            ->selectRaw('COUNT(*) as views, COUNT(DISTINCT visitor_hash) as visitors')
            ->toBase()->first();

        $bookings = ConsultationBooking::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        $contacts = ContactSubmission::query()->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'period'  => ['days' => $days, 'label' => "Last {$days} days", 'timezone' => 'UTC'],
            'traffic' => [
                'views'         => $traffic['views'],
                'dailyVisitors' => $traffic['dailyVisitors'],
                'viewsTrend'    => $this->trend($traffic['views'], (int) ($previous->views ?? 0)),
                'visitorsTrend' => $this->trend($traffic['dailyVisitors'], (int) ($previous->visitors ?? 0)),
                'chart'         => $traffic['chart'],
                'topPages'      => $this->topPages($currentStart->toDateString(), $today->toDateString()),
                'enabled'       => $traffic['enabled'],
            ],
            'newsletter' => $this->newsletter($currentStart, $previousStart),
            'content'    => [
                'articles'  => $this->contentCounts(Article::query(), scheduled: true),
                'galleries' => $this->contentCounts(Photo::query(), scheduled: true),
                'projects'  => $this->contentCounts(Project::query(), scheduled: false),
                'media'     => Media::query()->whereIsOriginal()->count(),
            ],
            'bookings' => [
                'pending'   => (int) $bookings->get('pending', 0),
                'confirmed' => (int) $bookings->get('confirmed', 0),
            ],
            'contacts' => [
                'new'  => (int) $contacts->get(ContactSubmission::STATUS_NEW, 0),
                'open' => (int) $contacts->get(ContactSubmission::STATUS_NEW, 0) + (int) $contacts->get(ContactSubmission::STATUS_READ, 0),
            ],
            'recentContent' => $this->recentContent(),
        ];
    }

    private function newsletter(CarbonInterface $currentStart, CarbonInterface $previousStart): array
    {
        $counts = NewsletterSubscriber::query()
            ->selectRaw('COUNT(*) as total, COUNT(confirmed_at) as confirmed, COUNT(unsubscribed_at) as unsubscribed')
            ->selectRaw('COUNT(CASE WHEN confirmed_at IS NOT NULL AND unsubscribed_at IS NULL THEN 1 END) as active')
            ->selectRaw('COUNT(CASE WHEN confirmed_at IS NULL AND unsubscribed_at IS NULL THEN 1 END) as pending')
            ->selectRaw('COUNT(CASE WHEN created_at >= ? THEN 1 END) as recent', [$currentStart])
            ->selectRaw('COUNT(CASE WHEN created_at >= ? AND created_at < ? THEN 1 END) as previous', [$previousStart, $currentStart])
            ->toBase()->first();

        return [
            'active'           => (int) $counts->active,
            'newSubscribers'   => (int) $counts->recent,
            'newTrend'         => $this->trend((int) $counts->recent, (int) $counts->previous),
            'pending'          => (int) $counts->pending,
            'unsubscribed'     => (int) $counts->unsubscribed,
            'confirmationRate' => $counts->total > 0 ? (int) round(($counts->confirmed / $counts->total) * 100) : 0,
        ];
    }

    private function contentCounts(Builder $query, bool $scheduled): array
    {
        $counts = $query->selectRaw('COUNT(*) as total')
            ->selectRaw('COUNT(CASE WHEN status = ? THEN 1 END) as drafts', ['draft'])
            ->selectRaw(
                $scheduled
                    ? 'COUNT(CASE WHEN status = ? AND published_at <= ? THEN 1 END) as published'
                    : 'COUNT(CASE WHEN status = ? THEN 1 END) as published',
                $scheduled ? ['published', now()] : ['published']
            )->toBase()->first();

        return ['total' => (int) $counts->total, 'published' => (int) $counts->published, 'drafts' => (int) $counts->drafts];
    }

    private function trend(int $current, int $previous): array
    {
        if ($previous === 0) {
            return [
                'direction' => $current > 0 ? 'new' : 'flat',
                'percent'   => null,
            ];
        }

        $percent = (int) round((($current - $previous) / $previous) * 100);

        return [
            'direction' => $percent > 0 ? 'up' : ($percent < 0 ? 'down' : 'flat'),
            'percent'   => abs($percent),
        ];
    }

    private function recentContent(): array
    {
        $columns = ['id', 'title', 'slug', 'status', 'updated_at'];

        return collect([
            ...$this->recentEntries(Article::query()->latest('updated_at')->limit(5)->get($columns), 'Article', 'admin.blog.edit'),
            ...$this->recentEntries(Photo::query()->latest('updated_at')->limit(5)->get($columns), 'Gallery', 'admin.photography.edit'),
            ...$this->recentEntries(Project::query()->latest('updated_at')->limit(5)->get($columns), 'Project', 'admin.projects.edit'),
        ])->sortByDesc('updatedAt')->take(5)->values()->all();
    }

    private function topPages(string $start, string $end): array
    {
        return PageView::query()
            ->whereBetween('viewed_on', [$start, $end])
            ->select('path')
            ->selectRaw('COUNT(*) as views, COUNT(DISTINCT visitor_hash) as visitors')
            ->groupBy('path')
            ->orderByDesc('views')
            ->limit(5)
            ->toBase()->get()
            ->map(fn (\stdClass $page): array => [
                'path'     => $page->path,
                'views'    => (int) $page->views,
                'visitors' => (int) $page->visitors,
                'url'      => route('admin.seo.page', ['path' => $page->path]),
            ])->all();
    }

    private function recentEntries(Collection $entries, string $type, string $routeName): array
    {
        return $entries->map(fn ($entry): array => [
            'id'        => $type.'-'.$entry->getKey(),
            'type'      => $type,
            'title'     => $entry->title ?: "Untitled {$type}",
            'status'    => $entry->status,
            'updatedAt' => $entry->updated_at?->toIso8601String(),
            'url'       => route($routeName, $entry),
        ])->all();
    }
}
