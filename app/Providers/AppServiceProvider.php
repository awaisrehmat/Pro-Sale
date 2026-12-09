<?php

namespace App\Providers;

use App\Domain\Accounting\Listeners\OperationalAccountingSubscriber;
use App\Domain\Accounting\Observers\{LedgerEntryObserver, TransactionObserver};
use App\Domain\Accounting\Services\LedgerWriteGuard;
use App\Models\{LedgerEntry, Transaction};
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Event, RateLimiter};
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Tenancy\CompanyContext::class);
        $this->app->singleton(\App\Tenancy\FinancialYearContext::class);
        $this->app->singleton(LedgerWriteGuard::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Transaction::observe(TransactionObserver::class);
        LedgerEntry::observe(LedgerEntryObserver::class);
        Event::subscribe(OperationalAccountingSubscriber::class);

        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(10)->by($email.'|'.$request->ip());
        });
    }
}
