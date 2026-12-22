<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Auth\Models\User;
use Modules\Shared\Http\Middleware\HandleInertiaRequests;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->middleware = new HandleInertiaRequests;
});

test('middleware shares user data when authenticated', function () {
    $user = User::factory()->create([
        'name'  => 'Test User',
        'email' => 'test@example.com',
    ]);

    Route::middleware(['web', 'auth', HandleInertiaRequests::class])
        ->get('/test-route', function () {
            return inertia('TestPage');
        });

    $response = $this->actingAs($user)->get('/test-route');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('auth.user')
        ->where('auth.user.name', 'Test User')
        ->where('auth.user.email', 'test@example.com')
    );
});

test('middleware shares null user when guest', function () {
    Route::middleware(['web', HandleInertiaRequests::class])
        ->get('/test-route', function () {
            return inertia('TestPage');
        });

    $response = $this->get('/test-route');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->where('auth.user', null)
    );
});

test('middleware shares translations for default locale', function () {
    app()->setLocale('en');

    Route::middleware(['web', HandleInertiaRequests::class])
        ->get('/test-route', function () {
            return inertia('TestPage');
        });

    $response = $this->get('/test-route');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('translations')
    );
});

test('middleware handles missing language files gracefully', function () {
    app()->setLocale('nonexistent');

    Route::middleware(['web', HandleInertiaRequests::class])
        ->get('/test-route', function () {
            return inertia('TestPage');
        });

    $response = $this->get('/test-route');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('translations')
    );
});

test('middleware handles active module translations', function () {
    // Mock the request to have an active module
    $this->mock(Request::class, function ($mock) {
        $mock->shouldReceive('route')
            ->andReturn((object) ['getPrefix' => fn () => 'auth']);
    });

    Route::middleware(['web', HandleInertiaRequests::class])
        ->prefix('auth')
        ->get('/test-route', function () {
            return inertia('TestPage');
        });

    $response = $this->get('/auth/test-route');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('translations')
    );
});

test('middleware extracts module from route prefix', function () {
    Route::middleware(['web', HandleInertiaRequests::class])
        ->prefix('auth')
        ->get('/test-route', function () {
            return inertia('TestPage');
        });

    $response = $this->get('/auth/test-route');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('translations')
    );
});

test('middleware handles routes without prefixes', function () {
    Route::middleware(['web', HandleInertiaRequests::class])
        ->get('/test-route', function () {
            return inertia('TestPage');
        });

    $response = $this->get('/test-route');

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->has('translations')
    );
});

test('middleware shares flattened application messages and skips invalid translation files', function () {
    $directory = sys_get_temp_dir().'/translations-'.bin2hex(random_bytes(8));
    $original  = lang_path();

    try {
        File::ensureDirectoryExists($directory.'/en');
        File::put($directory.'/en/sample.php', "<?php return ['form' => ['required' => 'Required']];");
        File::put($directory.'/en/invalid.php', "<?php return 'invalid content';");
        app()->useLangPath($directory);

        $this->get(route('login'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('translations', fn ($values) => $values->get('sample.form.required') === 'Required' && ! $values->has('invalid'))
        );
    } finally {
        app()->useLangPath($original);
        File::deleteDirectory($directory);
    }
});

test('module translations use the current locale', function (string $locale, string $label) {
    $this->withUnencryptedCookie('locale', $locale)->get(route('login'))->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('translations', fn ($values) => $values->get('table.table.actions_button') === $label)
        );
})->with([['en', 'Actions'], ['ja', 'アクション']]);

test('partial visits skip billing checks when the sidebar is omitted', function () {
    $user   = User::factory()->create();
    $checks = 0;
    Gate::before(function () use (&$checks) {
        $checks++;
    });
    Route::middleware('web')->get('/sidebar-test', fn () => inertia('TestPage', ['value' => 42]));

    $this->actingAs($user)->withHeaders([
        'X-Inertia'                   => 'true',
        'X-Inertia-Version'           => $this->middleware->version(request()),
        'X-Inertia-Partial-Component' => 'TestPage',
        'X-Inertia-Partial-Data'      => 'value',
    ])->get('/sidebar-test')->assertOk()->assertJsonPath('props.value', 42)->assertJsonMissingPath('props.billingAccess');
    expect($checks)->toBe(0);
});

test('route definitions are shared once for the initial server render', function () {
    config(['inertia.ssr.enabled' => true]);
    $request = Request::create('/login');
    expect($this->middleware->share($request)['ziggy']()['routes'])->toHaveKey('login');

    $request->headers->set('X-Inertia', 'true');
    expect($this->middleware->share($request)['ziggy']())->toBe([
        'url'      => url('/'),
        'location' => $request->url(),
    ]);

    $request->headers->remove('X-Inertia');
    config(['inertia.ssr.enabled' => false]);
    expect($this->middleware->share($request)['ziggy']())->not->toHaveKey('routes');
});
