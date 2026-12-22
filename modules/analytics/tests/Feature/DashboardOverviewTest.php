<?php

declare(strict_types=1);

use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Analytics\Models\PageView;
use Modules\Analytics\Services\DashboardOverview;
use Modules\Auth\Models\User;
use Modules\Billing\Services\BillingDashboard;
use Modules\Blog\Models\Article;
use Modules\Frontend\Models\ConsultationBooking;
use Modules\Frontend\Models\ContactSubmission;
use Modules\Frontend\Models\NewsletterSubscriber;
use Modules\Photography\Models\Photo;
use Modules\Projects\Models\Project;
use Modules\Shared\Http\Middleware\HandleInertiaRequests;

uses(RefreshDatabase::class);

test('dashboard summarizes traffic subscribers and content without external analytics', function () {
    $this->travelTo(now('UTC')->setDate(2026, 9, 19)->setTime(12, 0));

    PageView::query()->insert([
        dashboardPageView('current-1', '/articles/story', now('UTC')->subDay(), 'visitor-a'),
        dashboardPageView('current-2', '/articles/story', now('UTC')->subDay(), 'visitor-b'),
        dashboardPageView('previous', '/', now('UTC')->subDays(31), 'visitor-old'),
    ]);
    NewsletterSubscriber::query()->create([
        'email'            => 'reader@example.org',
        'confirmation_key' => Str::random(64),
        'confirmed_at'     => now(),
    ]);
    Article::query()->create([
        'title'  => 'Published story', 'slug' => 'published-story', 'content' => 'Story',
        'status' => 'published', 'published_at' => now()->subDay(),
    ]);
    Photo::query()->create(['title' => 'Draft gallery', 'slug' => 'draft-gallery', 'status' => 'draft']);

    $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('dashboard')
            ->where('overview.period.days', 30)
            ->where('overview.traffic.views', 2)
            ->where('overview.traffic.dailyVisitors', 2)
            ->where('overview.traffic.viewsTrend.direction', 'up')
            ->where('overview.traffic.viewsTrend.percent', 100)
            ->where('overview.traffic.topPages.0.path', '/articles/story')
            ->where('overview.traffic.topPages.0.views', 2)
            ->where('overview.traffic.topPages.0.visitors', 2)
            ->where('overview.newsletter.active', 1)
            ->where('overview.newsletter.newSubscribers', 1)
            ->where('overview.newsletter.confirmationRate', 100)
            ->where('overview.content.articles.published', 1)
            ->where('overview.content.galleries.drafts', 1)
            ->has('overview.recentContent', 2)
            ->missing('analytics'));
});

function dashboardPageView(string $event, string $path, CarbonInterface $viewedAt, string $visitor): array
{
    return [
        'event_key'     => hash('sha256', $event), 'visitor_hash' => hash('sha256', $visitor),
        'viewed_on'     => $viewedAt->toDateString(), 'viewed_at' => $viewedAt, 'path' => $path,
        'referrer_host' => null, 'browser' => 'Chrome', 'platform' => 'macOS', 'device' => 'desktop',
    ];
}

test('the overview reads each set of totals once regardless of dataset size', function () {
    $this->travelTo(now('UTC')->setDate(2026, 9, 19)->setTime(12, 0));
    $overview = app(DashboardOverview::class);
    $measure  = function () use ($overview): array {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $data  = $overview->get();
            $count = count(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        return [$data, $count];
    };

    [$empty, $emptyQueries] = $measure();
    expect($empty['newsletter']['confirmationRate'])->toBe(0)
        ->and($empty['recentContent'])->toBe([]);

    foreach ([0, 29, 30, 59, 60] as $age) {
        NewsletterSubscriber::create([
            'email'            => "subscriber{$age}@example.org",
            'confirmation_key' => Str::random(64),
            'created_at'       => now('UTC')->startOfDay()->subDays($age),
            'confirmed_at'     => $age < 30 ? now() : null,
            'unsubscribed_at'  => $age === 29 ? now() : null,
        ]);
    }
    foreach (['new', 'read', 'resolved'] as $status) {
        ContactSubmission::create([
            'name'    => 'Reader', 'email' => 'reader@example.org', 'topic' => 'other',
            'subject' => 'Question', 'message' => 'Hello', 'status' => $status,
        ]);
    }
    foreach (['pending', 'confirmed', 'cancelled'] as $status) {
        ConsultationBooking::create([
            'name'       => 'Reader', 'email' => 'reader@example.org', 'profession' => 'Designer',
            'slot_start' => now()->addDay(), 'status' => $status,
        ]);
    }
    foreach ([Article::class, Photo::class] as $model) {
        foreach (['scheduled', 'visible', 'draft'] as $slug) {
            $model::create([
                'title'        => $slug, 'slug' => $slug, 'content' => 'Story',
                'status'       => $slug === 'draft' ? 'draft' : 'published',
                'published_at' => $slug === 'scheduled' ? now()->addDay() : now()->subDay(),
            ]);
        }
    }
    Project::create(['title' => 'Live', 'slug' => 'live', 'description' => 'Work']);
    Project::create(['title' => 'Old', 'slug' => 'old', 'description' => 'Work'])->delete();

    [$data, $queries] = $measure();
    expect($data['newsletter'])->toBe([
        'active'  => 1, 'newSubscribers' => 2, 'newTrend' => ['direction' => 'flat', 'percent' => 0],
        'pending' => 3, 'unsubscribed' => 1, 'confirmationRate' => 40,
    ])->and($data['bookings'])->toBe(['pending' => 1, 'confirmed' => 1])
        ->and($data['contacts'])->toBe(['new' => 1, 'open' => 2])
        ->and($data['content']['articles'])->toBe(['total' => 3, 'published' => 1, 'drafts' => 1])
        ->and($data['content']['galleries'])->toBe(['total' => 3, 'published' => 1, 'drafts' => 1])
        ->and($data['content']['projects'])->toBe(['total' => 1, 'published' => 1, 'drafts' => 0])
        ->and($data['recentContent'])->toHaveCount(5)
        ->and($queries)->toBe($emptyQueries)->toBeLessThanOrEqual(13);
});

test('partial dashboard visits skip unrequested summaries', function () {
    $this->mock(DashboardOverview::class)->shouldNotReceive('get');
    $this->mock(BillingDashboard::class)->shouldNotReceive('get');
    $this->actingAs(User::factory()->create()->assignRole('admin'))->withHeaders([
        'X-Inertia'                   => 'true',
        'X-Inertia-Version'           => app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'dashboard',
        'X-Inertia-Partial-Data'      => 'canCreateInvoice',
    ])->get(route('dashboard'))->assertOk()
        ->assertJsonPath('props.canCreateInvoice', true)
        ->assertJsonMissingPath('props.overview')
        ->assertJsonMissingPath('props.billing');
});
