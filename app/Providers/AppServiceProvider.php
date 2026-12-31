<?php

namespace App\Providers;

use App\Enums\JourneyModule;
use App\Enums\NotificationCategory;
use App\Listeners\EndLoginSession;
use App\Listeners\StartLoginSession;
use App\Models\Customer;
use App\Models\CustomerAssignment;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\User;
use App\Observers\CustomerObserver;
use App\Services\Cibil\CibilClient;
use App\Services\Cibil\FakeCibilClient;
use App\Services\Cibil\SurepassCibilClient;
use App\Services\Cibil\UnconfiguredCibilClient;
use App\Services\DailyCommitmentGate;
use App\Services\Journey\CustomerJourneyAccessService;
use App\Services\MonthlyTargetGate;
use App\Support\CustomerStatusCatalog;
use App\Support\Demo\DemoContext;
use App\Support\FollowUpCalendarCache;
use App\Support\LeadStatusCatalog;
use App\Support\ReportingSnapshot;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\Events\QueueBusy;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {

        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }

        /*
         * Shared for the request so the panel middleware and the blocking
         * prompt component answer "are this month's targets fixed?" from
         * one memoized result instead of re-running the same queries on
         * every panel page load.
         */
        $this->app->singleton(MonthlyTargetGate::class);
        $this->app->singleton(DailyCommitmentGate::class);

        /*
         * The employees / reporting-history read every hierarchy walk is
         * built from, shared for the request or queue job. Retired on any
         * write to those tables in boot() below.
         */
        $this->app->scoped(ReportingSnapshot::class);

        /* The Admin-managed lead statuses, read once per request. */
        $this->app->scoped(LeadStatusCatalog::class);

        /* The Admin-managed reasons behind each customer status. */
        $this->app->scoped(CustomerStatusCatalog::class);

        /*
         * The credit bureau behind the CIBIL module (config/cibil.php). The
         * /demo environment always gets the fake bureau, so a demo pull never
         * reaches (or is billed by) the real one; outside it, Surepass only
         * when CIBIL_DRIVER says so, and the fake bureau is never bound in
         * production, whatever the env says.
         */
        $this->app->bind(CibilClient::class, fn (): CibilClient => match (true) {
            DemoContext::isActive() => new FakeCibilClient,
            config('cibil.driver') === 'surepass' => SurepassCibilClient::fromConfig(),
            config('cibil.driver') === 'fake' && ! $this->app->environment('production') => new FakeCibilClient,
            default => new UnconfiguredCibilClient,
        });
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //

        Event::listen(
            Login::class,
            StartLoginSession::class
        );

        Event::listen(
            Logout::class,
            EndLoginSession::class
        );

        Customer::observe(CustomerObserver::class);

        $this->retireReportingSnapshotOnChange();

        /*
         * The follow-up calendars cache each month's day chips
         * (FollowUpCalendarCache); any follow-up, and any assignment or
         * lead that decides who sees one, retires those caches.
         */
        foreach ([FollowUp::class, CustomerAssignment::class, Lead::class] as $model) {
            $model::saved(fn () => FollowUpCalendarCache::flush());
            $model::deleted(fn () => FollowUpCalendarCache::flush());
        }

        /*
         * Files every bell notification under a tab (see NotificationCategory)
         * at the moment it is stored, whoever sent it — the bell and the
         * reminder pop-up group and filter on this column.
         */
        DatabaseNotification::creating(function (DatabaseNotification $notification): void {
            $data = is_array($notification->data) ? $notification->data : (json_decode((string) $notification->data, true) ?: []);

            $notification->category ??= NotificationCategory::fromNotificationData($data)->value;
        });

        /*
         * Server-side authority for Manager-stage journey actions. Delegates
         * entirely to CustomerJourneyAccessService so there is a single
         * source of truth shared by canEdit()/getEloquentQuery() checks and
         * any explicit $user->can() call in an action handler.
         */
        Gate::define(
            'perform-journey-action',
            fn (User $user, Customer $customer, JourneyModule $module) => app(CustomerJourneyAccessService::class)
                ->decide($user, $customer, $module)
                ->allowed
        );

        /*
         * Fired by the scheduled `queue:monitor` check in routes/console.php
         * when the default queue backs up past its threshold — usually
         * means the Supervisor-managed workers are down or overwhelmed.
         * MAIL_MAILER is 'log' in this environment (no real outbound
         * channel configured), so this only reaches storage/logs for now;
         * wire a real notification channel here if one gets added later.
         */
        Event::listen(function (QueueBusy $event) {
            Log::critical('Queue backlog exceeds threshold', [
                'connection' => $event->connectionName,
                'queue' => $event->queue,
                'size' => $event->size,
            ]);
        });

        $this->registerAmountInWordsMacro();
    }

    /**
     * ReportingSnapshot shares one read of the reporting tables per request.
     * Any statement that writes to them, whichever way it was issued, and
     * any rolled-back transaction (whose writes the memo may have read)
     * clears it, so a walk after a change always sees the change.
     */
    protected function retireReportingSnapshotOnChange(): void
    {
        Event::listen(QueryExecuted::class, function (QueryExecuted $query): void {
            if (ReportingSnapshot::changesReportingData($query->sql)) {
                $this->app->make(ReportingSnapshot::class)->flush();
            }
        });

        Event::listen(TransactionRolledBack::class, function (): void {
            $this->app->make(ReportingSnapshot::class)->flush();
        });
    }

    /**
     * TextInput::amountInWords() reads a rupee figure back under the field —
     * "₹12,50,000 — Twelve Lakh Fifty Thousand" — so a stray zero or a
     * missing digit is caught before it is saved.
     *
     * It keeps whatever ->helperText() / ->belowContent() the field already
     * has (both share the below-content slot, so it must be chained AFTER
     * them), strips Indian grouping commas before parsing, and makes the
     * field live on blur unless it is already live. Pass a bool or Closure
     * to show the words only conditionally (e.g. a fixed payout, not a %).
     */
    protected function registerAmountInWordsMacro(): void
    {
        TextInput::macro('amountInWords', function (bool|Closure $condition = true): TextInput {
            /** @var TextInput $this */
            $existingBelowContent = $this->childComponents[Field::BELOW_CONTENT_SCHEMA_KEY] ?? null;

            if ($this->isLive === null) {
                $this->live(onBlur: true);
            }

            return $this->belowContent(function (Component $component, $state) use ($condition, $existingBelowContent): array {
                $existing = $component->evaluate($existingBelowContent);

                $components = array_values(array_filter(
                    is_array($existing) ? $existing : [$existing],
                    fn ($item): bool => filled($item),
                ));

                if (! $component->evaluate($condition)) {
                    return $components;
                }

                $amount = preg_replace('/[^0-9.]/', '', (string) (is_scalar($state) ? $state : ''));

                if ($amount === '' || ! is_numeric($amount)) {
                    return $components;
                }

                $components[] = Text::make(indianAmountInWordsWithPaise($amount));

                return $components;
            });
        });

        /*
         * TextInput::indianAmount() is the one way to take a rupee amount:
         * the box shows Indian grouping with paise kept ("12,50,000.50"),
         * regrouped when the field loses focus; the value is saved as plain
         * digits; a "₹" prefix is added unless the field has one; and the
         * figure is read back in words underneath (pass words: false on a
         * read-only computed figure, where words would only be clutter).
         * Replaces ->numeric() on the field — a number input cannot hold
         * commas — with a pattern rule instead. Do not combine it with a
         * field's own formatStateUsing() / dehydrateStateUsing(): those are
         * single callbacks and this macro sets both.
         */
        TextInput::macro('indianAmount', function (bool $words = true, bool $allowNegative = false, float|Closure|null $min = null, float|Closure|null $max = null): TextInput {
            /** @var TextInput $this */
            $this->numeric(false)
                ->inputMode('decimal')
                ->formatStateUsing(fn ($state): ?string => filled($state) ? indianNumberFormat($state) : null)
                ->dehydrateStateUsing(function ($state): ?string {
                    $clean = preg_replace('/[^0-9.\-]/', '', (string) $state);

                    return $clean === '' || $clean === '-' ? null : $clean;
                })
                ->rule($allowNegative ? 'regex:/^-?[0-9,]*(\.[0-9]{1,2})?$/' : 'regex:/^[0-9,]*(\.[0-9]{1,2})?$/')
                ->validationMessages(['regex' => $allowNegative
                    ? 'Enter an amount in rupees, up to two decimal places.'
                    : 'Enter an amount of zero or more, up to two decimal places.']);

            // minValue()/maxValue() would compare the text's LENGTH now that
            // the field is not numeric, so the bounds are checked here on the
            // amount itself.
            if ($min !== null || $max !== null) {
                $this->rule(fn (TextInput $component): Closure => function (string $attribute, $value, Closure $fail) use ($component, $min, $max): void {
                    $amount = preg_replace('/[^0-9.\-]/', '', (string) $value);

                    if ($amount === '' || ! is_numeric($amount)) {
                        return;
                    }

                    $lower = $component->evaluate($min);
                    $upper = $component->evaluate($max);

                    if ($lower !== null && (float) $amount < (float) $lower) {
                        $fail('Enter at least ₹'.indianNumberFormat($lower).'.');
                    }

                    if ($upper !== null && (float) $amount > (float) $upper) {
                        $fail('Enter no more than '.indianNumberFormat($upper).'.');
                    }
                });
            }

            // Read the raw property: a prefix set with a closure (e.g. "₹" or
            // none, depending on another field) must not be evaluated here.
            if ($this->prefixLabel === null) {
                $this->prefix('₹');
            }

            // Regroup when the field loses focus. Harmless on a read-only
            // field (it never fires there); checking disabled here would
            // evaluate the field before its form exists.
            if ($this->isLive === null) {
                $this->live(onBlur: true);
            }

            $this->afterStateUpdated(function ($state, TextInput $component): void {
                if (filled($state)) {
                    $component->state(indianNumberFormat($state));
                }
            });

            return $words ? $this->amountInWords() : $this;
        });
    }
}
