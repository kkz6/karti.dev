<?php

declare(strict_types=1);

namespace Modules\Analytics\Services;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Spatie\Analytics\Facades\Analytics;
use Spatie\Analytics\Period;

class GoogleAnalyticsReport
{
    public function get(int $days): array
    {
        // Quick pre-flight checks to surface actionable errors
        $propertyId      = config('analytics.property_id');
        $credentialsPath = config('analytics.service_account_credentials_json');

        if (empty($propertyId)) {
            return $this->emptyReport('Missing ANALYTICS_PROPERTY_ID. Set it in your .env to your GA4 Property ID.');
        }

        if (! is_string($credentialsPath) || ! file_exists($credentialsPath)) {
            return $this->emptyReport('Google Analytics credentials are not configured.');
        }

        $today = Carbon::now();
        $key   = 'seo.google-report.'.hash('sha256', (string) $propertyId).'.'.$today->toDateString().'.'.$days;

        try {
            return Cache::remember($key, $today->copy()->addMinutes(15), fn () => $this->fetchAnalyticsData($days, $today));
        } catch (\Throwable $error) {
            report($error);

            return $this->emptyReport('Google Analytics is temporarily unavailable. Check the server logs for details.');
        }
    }

    private function fetchAnalyticsData(int $days, Carbon $today): array
    {
        $start  = $today->copy()->startOfDay()->subDays($days - 1);
        $period = Period::create($start, $today);

        $visitorsAndPageViews      = Analytics::fetchTotalVisitorsAndPageViews($period, $days);
        $totalVisitorsAndPageViews = Analytics::get($period, ['activeUsers', 'screenPageViews', 'averageSessionDuration', 'bounceRate']);
        $mostVisitedPages          = Analytics::fetchMostVisitedPages($period, 10);
        $topReferrers              = Analytics::fetchTopReferrers($period, 10);
        $topCountries              = Analytics::fetchTopCountries($period, 10);

        $firstTotals    = $totalVisitorsAndPageViews->first();
        $totalVisitors  = (int) (data_get($firstTotals, 'activeUsers') ?? data_get($firstTotals, 'visitors') ?? 0);
        $totalPageViews = (int) (data_get($firstTotals, 'screenPageViews') ?? data_get($firstTotals, 'pageViews') ?? 0);

        $previousPeriod = Period::create(
            $start->copy()->subDays($days),
            $start->copy()->subDay()->endOfDay()
        );
        $previousTotal    = Analytics::get($previousPeriod, ['activeUsers']);
        $previousFirst    = $previousTotal->first();
        $previousVisitors = (int) (data_get($previousFirst, 'activeUsers') ?? data_get($previousFirst, 'visitors') ?? 0);

        $visitorChange = $previousVisitors > 0
            ? round((($totalVisitors - $previousVisitors) / $previousVisitors) * 100, 1)
            : 0;

        return [
            'chartData' => $this->dailyChart($visitorsAndPageViews, $start, $days),
            'stats'     => [
                'totalVisitors'      => $totalVisitors,
                'totalPageViews'     => $totalPageViews,
                'visitorChange'      => $visitorChange,
                'avgSessionDuration' => $this->formatDuration((float) (data_get($firstTotals, 'averageSessionDuration') ?? 0)),
                'bounceRate'         => round((float) (data_get($firstTotals, 'bounceRate') ?? 0) * 100, 1),
            ],
            'mostVisitedPages' => $mostVisitedPages->map(function ($page) {
                return [
                    'path'  => (string) (data_get($page, 'fullPageUrl') ?? data_get($page, 'pagePath') ?? '/'),
                    'title' => (string) (data_get($page, 'pageTitle') ?? 'Unknown'),
                    'views' => (int) (data_get($page, 'screenPageViews') ?? data_get($page, 'pageViews') ?? 0),
                ];
            })->take(5)->toArray(),
            'topReferrers' => $topReferrers->map(function ($referrer) {
                return [
                    'source'   => (string) (data_get($referrer, 'pageReferrer') ?: 'Direct'),
                    'views'    => (int) (data_get($referrer, 'screenPageViews') ?? data_get($referrer, 'pageViews') ?? 0),
                ];
            })->take(5)->toArray(),
            'topCountries' => $topCountries->map(function ($country) {
                $nameOrCode = (string) (
                    data_get($country, 'country')
                    ?? data_get($country, 'countryName')
                    ?? data_get($country, 'countryId')
                    ?? 'Unknown'
                );

                return [
                    'country'  => $nameOrCode,
                    'views'    => (int) (data_get($country, 'screenPageViews') ?? 0),
                ];
            })->take(5)->toArray(),
            'configured' => true,
        ];
    }

    private function dailyChart(Collection $rows, Carbon $start, int $days): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $byDate = $rows->keyBy(function (array $row): string {
            $date = $row['date'];

            return $date instanceof DateTimeInterface ? $date->format('Y-m-d') : Carbon::parse($date)->toDateString();
        });

        $chart = [];
        for ($offset = 0; $offset < $days; $offset++) {
            $date    = $start->copy()->addDays($offset)->toDateString();
            $row     = $byDate->get($date);
            $chart[] = [
                'date'      => $date,
                'visitors'  => (int) ($row['activeUsers'] ?? $row['visitors'] ?? 0),
                'pageViews' => (int) ($row['screenPageViews'] ?? $row['pageViews'] ?? 0),
            ];
        }

        return $chart;
    }

    private function formatDuration(float $seconds): string
    {
        $minutes          = intdiv((int) $seconds, 60);
        $remainingSeconds = (int) $seconds % 60;

        return sprintf('%d:%02d', $minutes, $remainingSeconds);
    }

    private function emptyReport(?string $error = null): array
    {
        return [
            'chartData'        => [],
            'stats'            => ['totalVisitors' => 0, 'totalPageViews' => 0, 'visitorChange' => 0, 'avgSessionDuration' => null, 'bounceRate' => null],
            'mostVisitedPages' => [],
            'topReferrers'     => [],
            'topCountries'     => [],
            'configured'       => false,
            'error'            => $error,
        ];
    }
}
