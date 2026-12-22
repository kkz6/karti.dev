<?php

declare(strict_types=1);

namespace Modules\Frontend\Http\Controllers;

use Inertia\Inertia;
use Inertia\Response;
use Modules\Media\Support\PublicImageSources;
use Modules\Projects\Models\Project;
use Modules\Seo\Support\SEOData;
use Modules\Shared\Http\Controllers\BaseController;

class ProjectsController extends BaseController
{
    public function index(): Response
    {
        $projects = Project::published()
            ->featured()
            ->ordered()
            ->get()
            ->map(function ($project) {
                return [
                    'name'        => $project->title,
                    'description' => $project->short_description ?? $project->description,
                    'link'        => [
                        'href'  => $project->project_url ?? $project->github_url ?? '#',
                        'label' => $project->project_url ? 'View project' : ($project->github_url ? 'View on GitHub' : 'View project'),
                    ],
                    'logo'         => $project->logo ?? $project->featured_image,
                    'technologies' => $project->technologies ?? [],
                ];
            })->toArray();

        $logos = app(PublicImageSources::class)->mediaForUrls(array_filter(array_column($projects, 'logo')));
        foreach ($projects as &$project) {
            if (isset($logos[$project['logo'] ?? ''])) {
                $project['logo'] = $logos[$project['logo']]->imageUrl('thumb');
            }
        }
        unset($project);

        $seoData = new SEOData(
            title: 'Projects - '.config('seo.site_name', config('app.name')),
            description: 'Things I\'ve made trying to put my dent in the universe. Explore open-source projects and software I\'ve built.',
            author: config('seo.author', 'Karthick'),
            image: config('seo.image'),
            url: url('/projects'),
            type: 'website',
            site_name: config('seo.site_name', config('app.name')),
            twitter_card: config('seo.twitter.card', 'summary_large_image'),
            twitter_site: config('seo.twitter.site'),
            twitter_creator: config('seo.twitter.creator'),
            robots: config('seo.robots', 'index,follow'),
            locale: config('seo.locale', 'en_US'),
        );

        return Inertia::render('frontend::projects', [
            'projects' => $projects,
            'seo'      => $seoData->toPageProps(),
        ]);
    }
}
