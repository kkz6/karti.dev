<?php

declare(strict_types=1);

namespace Modules\Shared\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Inertia\Middleware;
use Modules\Analytics\Services\PublicPageTracking;
use Modules\Auth\Models\User;
use Modules\Billing\Events\InvoiceDeliveryUpdated;
use Modules\Billing\Models\CreditNote;
use Modules\Billing\Models\Customer;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\Payment;
use Modules\Billing\Models\RecurringInvoice;
use Modules\Billing\Models\TaxRate;
use Modules\Billing\Settings\BillingSettings;
use Modules\Shared\Support\FlashNotifications;
use Tighten\Ziggy\Ziggy;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        // Crossing this boundary must unload analytics, rather than retain the public
        // document's Google script while Inertia swaps in a private page.
        $trackingScope = app(PublicPageTracking::class)->allows($request) ? 'public' : 'private';

        return $trackingScope.':'.parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'name'         => config('app.name'),
            'site'         => config('site.public'),
            'mediaLibrary' => [
                'defaultDisk' => config('mediable.default_disk'),
            ],
            'notifications'  => fn () => FlashNotifications::from($request),
            'settingsSaved'  => fn () => $request->session()->get('settings_saved', false),
            'newsletterForm' => fn () => [
                'started_at' => Crypt::encryptString((string) now()->timestamp),
            ],
            'newsletterStatus' => fn () => $request->session()->get('newsletter_status'),
            'auth'             => [
                'user' => $request->user(),
            ],
            'billingRealtime' => fn (): bool => InvoiceDeliveryUpdated::enabled(),
            'billingAccess'   => fn (): array => $this->billingAccess($request->user()),
            'route'           => [
                'name' => $request->route()?->getName(),
            ],
            'ziggy' => fn (): array => [
                ...($request->header('X-Inertia') || ! config('inertia.ssr.enabled')
                    ? ['url' => url('/')]
                    : (new Ziggy)->toArray()),
                'location' => $request->url(),
            ],
            'sidebarOpen'  => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'translations' => fn (): array => $this->translations(app()->getLocale()),
        ];
    }

    /** @return array<string, bool> */
    private function billingAccess(?User $user): array
    {
        $admin    = $user?->hasRole('super-admin') ?? false;
        $invoices = $user?->can('viewAny', Invoice::class) ?? false;

        return [
            'viewImports'        => $admin || $user?->can('import billing data'),
            'viewCredits'        => $user?->can('viewAny', CreditNote::class) ?? false,
            'viewReconciliation' => $admin || $user?->can('view payment reconciliation'),
            'viewRecurring'      => $invoices && $user->can('viewAny', RecurringInvoice::class),
            'viewPayments'       => $user?->can('viewAny', Payment::class) && $user->can('view', new Payment),
            'viewInvoices'       => $invoices,
            'viewCustomers'      => $user?->can('viewAny', Customer::class) ?? false,
            'viewTaxRates'       => $user?->can('viewAny', TaxRate::class) ?? false,
            'viewSettings'       => $user?->can('view', BillingSettings::class) ?? false,
        ];
    }

    /** @return array<string, mixed> */
    private function translations(string $locale): array
    {
        // Modular already registers the modules with translation directories.
        $paths = ['' => lang_path()];
        foreach (app('translator')->getLoader()->namespaces() as $namespace => $path) {
            if (str_starts_with($path, base_path('modules').DIRECTORY_SEPARATOR)) {
                $paths[$namespace.'.'] = $path;
            }
        }

        $messages = [];
        foreach ($paths as $prefix => $path) {
            $directory = $path.'/'.$locale;
            if (! File::isDirectory($directory)) {
                continue;
            }

            foreach (File::allFiles($directory) as $file) {
                if ($file->getExtension() !== 'php') {
                    continue;
                }

                $lines = File::getRequire($file->getRealPath());
                if (is_array($lines)) {
                    $messages = array_replace($messages, Arr::dot($lines, $prefix.$file->getBasename('.php').'.'));
                }
            }
        }

        return $messages;
    }
}
