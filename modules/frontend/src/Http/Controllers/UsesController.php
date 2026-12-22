<?php

declare(strict_types=1);

namespace Modules\Frontend\Http\Controllers;

use Illuminate\Database\Eloquent\Collection;
use Inertia\Inertia;
use Inertia\Response;
use Modules\Seo\Support\SEOData;
use Modules\Shared\Http\Controllers\BaseController;
use Modules\Tools\Models\Tool;
use Modules\Tools\Models\ToolCategory;

class UsesController extends BaseController
{
    public function index(): Response
    {
        $sections = ToolCategory::active()
            ->with(['tools' => function ($query) {
                $query->active()->ordered();
            }])
            ->ordered()
            ->get()
            ->map(function (ToolCategory $category): array {
                /** @var Collection<int, Tool> $tools */
                $tools = $category->tools;

                return [
                    'title' => $category->name,
                    'tools' => $tools->map(function (Tool $tool): array {
                        return [
                            'title'       => $tool->title,
                            'description' => $tool->description,
                            'href'        => $tool->url,
                        ];
                    })->all(),
                ];
            });

        $seoData = new SEOData(
            title: 'Uses - '.config('seo.site_name', config('app.name')),
            description: 'Software I use, gadgets I love, and other things I recommend. A comprehensive list of tools and equipment for developers.',
            author: config('seo.author', 'Karthick'),
            image: config('seo.image'),
            url: url('/uses'),
            type: 'website',
            site_name: config('seo.site_name', config('app.name')),
            twitter_card: config('seo.twitter.card', 'summary_large_image'),
            twitter_site: config('seo.twitter.site'),
            twitter_creator: config('seo.twitter.creator'),
            robots: config('seo.robots', 'index,follow'),
            locale: config('seo.locale', 'en_US'),
        );

        return Inertia::render('frontend::uses', [
            'sections' => $sections,
            'seo'      => $seoData->toPageProps(),
        ]);
    }
}
