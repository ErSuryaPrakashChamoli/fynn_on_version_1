<?php

namespace App\Filament\Resources\Customers\Schemas;

use App\Enums\CashbackType;
use App\Enums\JourneyModule;
use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\CustomerStatuses\Schemas\CustomerStatusFields;
use App\Models\Bank;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerCashbackRequest;
use App\Models\CustomerDocument;
use App\Models\CustomerPanRequest;
use App\Models\CustomerStageHistory;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\User;
use App\Rules\PanIsAvailable;
use App\Services\CustomerCashbackService;
use App\Services\CustomerEligibilityService;
use App\Services\CustomerJourneyService;
use App\Services\Journey\CustomerJourneyAccessService;
use App\Services\OtherBankSupportService;
use App\Services\PanDuplicateService;
use App\Support\CustomerStatusCatalog;
use App\Support\HierarchyHelper;
use App\Support\PanMatch;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\Action as FormAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

class CustomerForm
{
    /**
     * Stages after Step 1 (SFL).
     *
     * @var array<int, string>
     */
    protected const PAST_SFL = ['underwriting', 'approved', 'sanctioned', 'not_approved', 'dropped', 'carry_forward'];

    /**
     * Stages after Step 2 (Underwriting) and Step 3 (Credit Approval).
     *
     * @var array<int, string>
     */
    protected const PAST_UNDERWRITING = ['approved', 'sanctioned', 'not_approved', 'dropped', 'carry_forward'];

    protected static function lockCallerFields(?Customer $record): bool
    {
        if (! $record) {
            return false;
        }

        $employee = Filament::auth()->user()?->employee;

        return $employee?->designation !== Employee::DESIGNATION_ADMIN;
    }

    /**
     * Whether the signed-in user stands in for this customer's owner on
     * any of the given journey stages — as the backup of an active Team
     * Continuity rule or through an emergency takeover. A stand-in gets the
     * stage screens the owner's side works in, whatever their own role:
     * the rule the Admin approved, not their designation, is the grant.
     */
    protected static function actsForOwner(?Customer $record, JourneyModule ...$modules): bool
    {
        $user = Filament::auth()->user();

        if (! $record || ! $user instanceof User || $user->hasRole('Admin')) {
            return false;
        }

        $access = app(CustomerJourneyAccessService::class);

        foreach ($modules ?: JourneyModule::cases() as $module) {
            if ($access->actsForOwner($user, $record, $module)) {
                return true;
            }
        }

        return false;
    }

    protected static function lockDuplicatePan(?Customer $record, $livewire): bool
    {

        return self::lockCallerFields($record)
            || filled($livewire->existingCustomer);
    }

    /**
     * The typed PAN already belongs to another customer file or open lead
     * (set by the pan_number field / CreateCustomer::mount).
     */
    protected static function hasPanConflict(Get $get): bool
    {
        return filled($get('existing_customer_id')) || filled($get('existing_lead_id'));
    }

    protected static function existingPanRecord($livewire): ?PanMatch
    {
        if (! $livewire instanceof CreateCustomer) {
            return null;
        }

        if ($livewire->existingCustomer) {
            return PanMatch::fromCustomer($livewire->existingCustomer);
        }

        return $livewire->existingLead ? PanMatch::fromLead($livewire->existingLead) : null;
    }

    /**
     * A PAN typed on a new file is always checked against customers and
     * open leads (the lead being converted excluded). On an existing file
     * only a changed PAN is checked — older files may already share one.
     * The approved-request flow skips the check: the Admin allowed it.
     */
    protected static function panNeedsDuplicateCheck(?Customer $record, $livewire, ?string $pan): bool
    {
        if (self::isApprovedPanRequest($livewire)) {
            return false;
        }

        if (! $record) {
            return true;
        }

        return PanDuplicateService::normalize($record->pan_number) !== PanDuplicateService::normalize($pan);
    }

    protected static function lockAfterFilled(?Customer $record, string $field): bool
    {
        if (! $record) {
            return false; // Creating
        }

        return filled($record->{$field});
    }

    protected static function isApprovedPanRequest($livewire): bool
    {
        return $livewire instanceof CreateCustomer
            && $livewire->isApprovedPanRequest;
    }

    protected static function showPanRequests($livewire): bool
    {
        return $livewire instanceof CreateCustomer
            && $livewire->showPanRequests;
    }

    /**
     * The sanctioning / eligible bank choices, alphabetical. Shared with the
     * customer edit-request field registry (App\Support\CustomerEditableFields)
     * so both offer the same list.
     *
     * @return array<string, string>
     */
    /** One line under the Step 4 cashback amount: where the figure comes from. */
    protected static function cashbackFormStatus(?Customer $record): string
    {
        $live = $record ? app(CustomerCashbackService::class)->liveRequests($record) : collect();

        if ($live->isEmpty()) {
            return 'Comes from the case\'s cashback forms. No form is in progress on this file.';
        }

        $forms = $live
            ->map(fn (CustomerCashbackRequest $form): string => $form->voucher_no.' ('.strtolower($form->status->label()).')')
            ->implode(', ');
        $before = (float) ($record?->cashback_before_forms ?? 0) > 0
            ? ' plus ₹'.indianNumberFormat($record->cashback_before_forms).' entered before cashback forms'
            : '';

        return "From cashback form(s) {$forms}{$before}. Only the Admin changes an approved amount.";
    }

    /** The subvention a live cashback form declares for the case, if any (then Step 4 does not ask for it). */
    protected static function subventionFromCashbackForms(?Customer $record): ?float
    {
        return $record ? app(CustomerCashbackService::class)->subventionFromForms($record) : null;
    }

    /**
     * Step 4 (Disbursal) and its Finalize Disbursal button belong to the
     * Manager seat and everyone senior to it. Under skip-level reporting a
     * Team Leader can report straight to a Cluster Manager or Business Head,
     * and then nobody but the Admin could ever disburse that team's files.
     * Other Bank Support and a continuity stand-in for the owner get it too.
     */
    protected static function canWorkDisbursal(?Customer $record): bool
    {
        return auth()->user()->hasAnyRole(['Admin', 'Manager', 'Cluster Manager', 'Business Head', OtherBankSupportService::ROLE])
            || self::actsForOwner($record, JourneyModule::DisbursalProcessing);
    }

    /**
     * A journey box locks once the file has moved past its step, but only
     * when the saved file already holds a value for it. A required box left
     * empty (imported or older files) stays open so it can be filled;
     * otherwise every Save fails on a box nobody can edit.
     *
     * @param  array<int, string>  $laterStages
     */
    protected static function lockedPastStep(Get $get, ?Customer $record, string $field, array $laterStages): bool
    {
        return in_array(strtolower((string) $get('journey_status')), $laterStages, true)
            && filled($record?->getAttribute($field));
    }

    /**
     * Runs a stage-move check before the confirmation opens. When it refuses,
     * each message is shown under its box (as Save does) and a toast says
     * why, and the file stays where it is.
     *
     * @param  Closure(): void  $check
     *
     * @throws ValidationException
     */
    protected static function refuseIncompleteStep(Component $component, Closure $check): void
    {
        try {
            $check();
        } catch (ValidationException $exception) {
            $statePath = $component->getRootContainer()->getStatePath();

            Notification::make()
                ->danger()
                ->title('Fill the highlighted fields before moving this file on.')
                ->body(collect($exception->errors())->flatten()->implode(' '))
                ->send();

            throw ValidationException::withMessages(
                collect($exception->errors())
                    ->mapWithKeys(fn (array $messages, string $field): array => [($statePath ? "{$statePath}." : '').$field => $messages])
                    ->all()
            );
        }
    }

    /**
     * What "Approve & Move to Credit Approval" sends to the journey service.
     *
     * @return array<string, mixed>
     */
    protected static function approvalStepData(Get $get): array
    {
        return [
            'approved_loan_amount' => $get('approved_loan_amount'),
            'sanctioned_bank' => $get('sanctioned_bank'),
            'other_sanctioned_bank' => $get('other_sanctioned_bank'),
            'approved_remarks' => $get('approved_remarks'),
            'approval_date' => $get('approval_date'),
            'underwriting_reason' => $get('underwriting_reason'),
            'underwriting_remarks' => $get('underwriting_remarks'),
        ];
    }

    /**
     * What "Finalize Disbursal" sends to the journey service.
     *
     * @return array<string, mixed>
     */
    protected static function disbursalStepData(Get $get): array
    {
        return [
            'disbursal_status' => $get('disbursal_status'),
            'disbursal_reason' => $get('disbursal_reason'),
            'disbursal_date' => $get('disbursal_date'),
            'channel' => $get('channel'),
            'sanctioned_loan_amount' => $get('sanctioned_loan_amount'),
            'cashback_option' => $get('cashback_option'),
            'subvention' => $get('subvention'),
            'docking' => $get('docking'),
            'carry_forward_date' => $get('carry_forward_date'),
            'sanctioned_remarks' => $get('sanctioned_remarks'),
        ];
    }

    public static function bankOptions(): array
    {
        $banks = [
            'BFL Prime' => 'BFL Prime',
            'BFL Growth' => 'BFL Growth',
            'BFL SOL' => 'BFL SOL',
            'BFL RSL' => 'BFL RSL',
            'ABFL' => 'ABFL',
            'Incred' => 'Incred',
            'Fibe' => 'Fibe',
            'Poonawala' => 'Poonawala',
            'Finnable' => 'Finnable',
            'Tata Capital' => 'Tata Capital',
            'Piramal Finance' => 'Piramal Finance',
            'HDFC Bank' => 'HDFC Bank',
            'ICICI Bank' => 'ICICI Bank',
            'Axis Bank' => 'Axis Bank',
            'State Bank of India' => 'State Bank of India',
            'Kotak Mahindra Bank' => 'Kotak Mahindra Bank',
            'IndusInd Bank' => 'IndusInd Bank',
            'Yes Bank' => 'Yes Bank',
            'Punjab National Bank' => 'Punjab National Bank',
            'Bank of Baroda' => 'Bank of Baroda',
            'Canara Bank' => 'Canara Bank',
            'IDFC First Bank' => 'IDFC First Bank',
            'AU Small Finance Bank' => 'AU Small Finance Bank',
            'L&T Finance' => 'L&T Finance',
            // 'Other' => 'Other',
        ];

        asort($banks);

        return $banks;
    }

    public static function configure(Schema $schema): Schema
    {
        $banks = self::bankOptions();

        $currencyField = fn (string $name, string $label) => TextInput::make($name)
            ->label($label)
            ->prefix('₹')
            ->live(onBlur: true)
            ->formatStateUsing(fn ($state) => filled($state) ? indianCurrencyFormat($state) : null)
            ->afterStateUpdated(function ($state, Set $set) use ($name) {
                $value = preg_replace('/[^0-9]/', '', (string) $state);

                if ($value !== '') {
                    $set($name, indianCurrencyFormat($value));
                }
            })
            ->dehydrateStateUsing(fn ($state) => preg_replace('/[^0-9]/', '', (string) $state))
            ->visible(fn (Get $get) => $get('disbursal_status') === 'disbursed');

        return $schema

            ->components([
                // Sticky Journey Tracker Widget
                View::make('filament.components.customer-journey-progress')
                    ->key('customerJourneyProgress')
                    ->columnSpanFull()
                    ->visibleOn('edit')
                    ->extraAttributes([
                        // `.fi-main-ctn` is the page's own scroll container
                        // (see the global app-shell rules in theme.css), so
                        // sticking to its top edge is enough on its own —
                        // no more manually offsetting past the topbar.
                        'class' => 'sticky top-0 z-50 self-start',
                    ]),

                OtherBankSupportRemarksSection::make(),

                CustomerEligibilitySection::make(),

                Section::make(fn (Get $get): string => filled($get('existing_lead_id')) && blank($get('existing_customer_id'))
                    ? 'Existing Lead (Duplicate PAN)'
                    : 'Existing Customer')
                    ->key('existingCustomerSection')
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    // ->visible(function (Get $get, $livewire): bool {

                    //     if ($livewire->isApprovedPanRequest) {
                    //         return false;
                    //     }

                    //     return self::hasPanConflict($get);
                    // })
                    ->visible(function (Get $get, $livewire): bool {

                        if (self::isApprovedPanRequest($livewire)) {
                            return false;
                        }

                        return self::hasPanConflict($get);
                    })

                    ->headerActions([

                        Action::make('requestApproval')
                            ->label('Request Approval')
                            ->icon('heroicon-o-shield-check')
                            ->color('warning')
                            ->modalHeading('Duplicate PAN Approval Request')
                            ->modalSubmitActionLabel('Submit Request')
                            ->form([

                                Select::make('requested_bank_id')
                                    ->label('Requested Bank')
                                    ->options(Bank::pluck('bank_name', 'id'))
                                    ->searchable()
                                    ->required(),

                                Select::make('requested_loan_type')
                                    ->label('Loan Type')
                                    ->options([
                                        'personal_loan' => 'Personal Loan',
                                        'business_loan' => 'Business Loan',
                                        'home_loan' => 'Home Loan',
                                        'car_loan' => 'Car Loan',
                                        'education_loan' => 'Education Loan',
                                        'gold_loan' => 'Gold Loan',
                                        'lap' => 'Loan Against Property',
                                        'credit_card' => 'Credit Card',
                                        'overdraft' => 'Overdraft',
                                    ])
                                    ->required(),

                                Textarea::make('reason')
                                    ->rows(3)
                                    ->required(),
                            ])
                            ->action(function (array $data, $livewire, Get $get) {

                                $employee = Filament::auth()->user()?->employee;

                                // The clashing record: an existing customer file or
                                // an open lead (PanDuplicateService searches both).
                                $match = filled($get('existing_customer_id'))
                                    ? PanMatch::fromCustomer(Customer::findOrFail($get('existing_customer_id')))
                                    : PanMatch::fromLead(Lead::findOrFail($get('existing_lead_id')));

                                if (! $employee) {
                                    Notification::make()
                                        ->title('Only a login with an employee profile can request approval.')
                                        ->warning()
                                        ->send();

                                    return;
                                }

                                app(PanDuplicateService::class)->raise(
                                    $employee,
                                    $match,
                                    CustomerPanRequest::FOR_CUSTOMER,
                                    $data,
                                    leadId: $livewire->leadId ?? null,
                                    aiCustomerRecordId: $livewire->aiCustomerRecordId ?? null,
                                );

                                $livewire->approvalRequested = true;

                                Notification::make()
                                    ->title('Approval Request Submitted')
                                    ->body('Your request has been sent to Admin for approval.')
                                    ->success()
                                    ->send();
                            }),

                        // VIEW / HIDE REQUESTS
                        Action::make('togglePanRequests')
                            ->label(
                                fn ($livewire) => $livewire->showPanRequests
                                    ? 'Hide Requests'
                                    : 'View Requests'
                            )
                            ->icon(
                                fn ($livewire) => $livewire->showPanRequests
                                    ? 'heroicon-o-chevron-up'
                                    : 'heroicon-o-chevron-down'
                            )
                            ->color('gray')
                            ->action(function ($livewire) {
                                $livewire->showPanRequests =
                                    ! $livewire->showPanRequests;
                            }),
                    ])

                    ->schema([

                        Placeholder::make('customer_name')
                            ->label('Customer Name')
                            ->content(
                                fn ($livewire) => self::existingPanRecord($livewire)?->name
                            ),

                        Placeholder::make('mobile')
                            ->label('Mobile')
                            ->content(
                                fn ($livewire) => self::existingPanRecord($livewire)?->mobile
                            ),

                        Placeholder::make('owner')
                            ->label('Owner')
                            ->content(
                                fn ($livewire) => self::existingPanRecord($livewire)?->ownerName
                            ),

                        Placeholder::make('status')
                            ->label('Current Status')
                            ->content(
                                fn ($livewire) => self::existingPanRecord($livewire)?->status
                            ),

                        ViewField::make('pan_request_history')
                            ->view('filament.resources.customers.pages.pan-request-history')
                            ->viewData(function (Get $get) {

                                // Every earlier request for this PAN, whether it
                                // clashed with a customer file or a lead.
                                $pan = PanDuplicateService::normalize($get('pan_number'));

                                if (! $pan || ! self::hasPanConflict($get)) {
                                    return [
                                        'requests' => collect(),
                                    ];
                                }

                                // $user = auth()->user();
                                // $employee = $user?->employee;
                                $user = Filament::auth()->user();
                                $employee = $user?->employee;

                                if (! $employee) {
                                    return [
                                        'requests' => collect(),
                                    ];
                                }

                                $query = CustomerPanRequest::query()
                                    ->where('pan_number', $pan)
                                    ->latest();

                                /*
                                |--------------------------------------------------------------------------
                                | ADMIN
                                |--------------------------------------------------------------------------
                                | Admin can see ALL requests for this customer.
                                |--------------------------------------------------------------------------
                                */

                                if ($user->hasRole('Admin')) {
                                    return [
                                        'requests' => $query->get(),
                                    ];
                                }

                                /*
                                |--------------------------------------------------------------------------
                                | CLUSTER MANAGER
                                |--------------------------------------------------------------------------
                                | See requests raised by employees belonging to this cluster.
                                |--------------------------------------------------------------------------
                                */

                                if ($employee->designation === Employee::DESIGNATION_BUSINESS_HEAD) {

                                    // Their branch's requests: snapshotted under them, or raised by
                                    // somebody below them before the snapshot carried a Business Head.
                                    $query->where(fn ($query) => $query
                                        ->where('business_head_id', $employee->id)
                                        ->orWhereIn('requested_by', HierarchyHelper::visibleSubordinateIds($employee)));
                                } elseif ($employee->designation === Employee::DESIGNATION_CLUSTER) {

                                    $query->where('cluster_manager_id', $employee->id);
                                }

                                /*
                                |--------------------------------------------------------------------------
                                | MANAGER
                                |--------------------------------------------------------------------------
                                | See requests raised by employees under this manager.
                                |--------------------------------------------------------------------------
                                */ elseif ($employee->designation === Employee::DESIGNATION_MANAGER) {

                                    $query->where('manager_id', $employee->id);
                                }

                                /*
                                |--------------------------------------------------------------------------
                                | TEAM LEADER
                                |--------------------------------------------------------------------------
                                | See requests raised by callers under this team leader.
                                |--------------------------------------------------------------------------
                                */ elseif ($employee->designation === Employee::DESIGNATION_TEAM_LEADER) {

                                    $query->where('team_leader_id', $employee->id);
                                }

                                /*
                                |--------------------------------------------------------------------------
                                | CALLER
                                |--------------------------------------------------------------------------
                                | Caller can see only their own requests.
                                |--------------------------------------------------------------------------
                                */ elseif ($employee->designation === Employee::DESIGNATION_CALLER) {

                                    $query->where('requested_by', $employee->id);
                                }

                                /*
                                |--------------------------------------------------------------------------
                                | OTHER
                                |--------------------------------------------------------------------------
                                */ else {

                                    $query->where('requested_by', $employee->id);
                                }

                                return [
                                    'requests' => $query->get(),
                                ];
                            })
                            ->visible(fn ($livewire) => self::showPanRequests($livewire))
                            ->columnSpanFull(),

                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                // ->columns(2)
                //  ,

                // STAGE 0: Core Profile Details
                Section::make('Customer Basic Details')
                    ->icon(Heroicon::OutlinedUser)
                    // ->visible(
                    //     fn($livewire) =>
                    //     $livewire->panVerified
                    // )
                    ->schema([

                        Hidden::make('existing_customer_id')
                            ->dehydrated(false),

                        Hidden::make('existing_lead_id')
                            ->dehydrated(false),

                        Hidden::make('pan_status')
                            ->default('')
                            ->dehydrated(false),

                        Hidden::make('pan_loading')
                            ->default(false)
                            ->dehydrated(false),

                        // Checked against BOTH customers and open leads
                        // (PanDuplicateService). A clash blocks the file until
                        // an Admin approves a duplicate PAN request.
                        TextInput::make('pan_number')
                            ->label('PAN Number')
                            ->required()
                            ->live(onBlur: true)
                            ->maxLength(10)
                            ->minLength(10)

                            ->afterStateUpdated(function ($state, callable $set, $livewire, ?Customer $record) {

                                $set('pan_loading', true);
                                $set('pan_status', 'checking');

                                $state = (string) PanDuplicateService::normalize($state);

                                $set('pan_number', $state);

                                if (! PanDuplicateService::isWellFormed($state)) {
                                    $set('pan_status', '');
                                    $set('pan_loading', false);

                                    if (strlen($state) === 10) {
                                        $livewire->validateOnly('data.pan_number');
                                    }

                                    return;
                                }

                                $match = app(PanDuplicateService::class)->firstMatch(
                                    $state,
                                    ignoreCustomerId: $record?->id,
                                    ignoreLeadId: $livewire instanceof CreateCustomer ? $livewire->leadId : null,
                                );

                                // An existing file: only report, the PanIsAvailable
                                // rule refuses a changed PAN that clashes.
                                if ($record) {
                                    $set('pan_status', match (true) {
                                        PanDuplicateService::normalize($record->pan_number) === $state => '',
                                        $match !== null => 'exists',
                                        default => 'available',
                                    });
                                    $set('pan_loading', false);

                                    $livewire->validateOnly('data.pan_number');

                                    return;
                                }

                                if ($match?->isCustomer()) {

                                    // Existing customer found
                                    $customer = Customer::find($match->id);

                                    $set('existing_customer_id', $customer->id);
                                    $set('existing_lead_id', null);
                                    $set('pan_status', 'exists');

                                    $set('customer_name', $customer->customer_name);
                                    $set('mobile_no', $customer->mobile_no);
                                    $set('email', $customer->email);

                                    $livewire->existingCustomer = $customer;
                                    $livewire->existingLead = null;
                                    $livewire->panVerified = false;
                                } elseif ($match?->isLead()) {

                                    // Another open lead already carries this PAN
                                    $set('existing_customer_id', null);
                                    $set('existing_lead_id', $match->id);
                                    $set('pan_status', 'exists_lead');

                                    $livewire->existingCustomer = null;
                                    $livewire->existingLead = Lead::find($match->id);
                                    $livewire->panVerified = false;
                                } else {

                                    // PAN available
                                    $set('existing_customer_id', null);
                                    $set('existing_lead_id', null);
                                    $set('pan_status', 'available');

                                    $livewire->existingCustomer = null;
                                    $livewire->existingLead = null;
                                    $livewire->panVerified = true;
                                }

                                $set('pan_loading', false);
                            })

                            ->dehydrateStateUsing(
                                fn ($state) => PanDuplicateService::normalize($state)
                            )

                            ->rules([
                                'required',
                                'regex:/^[A-Z]{5}[0-9]{4}[A-Z]$/',
                            ])
                            ->rule(
                                fn (?Customer $record, $livewire): PanIsAvailable => new PanIsAvailable(
                                    ignoreCustomerId: $record?->id,
                                    ignoreLeadId: $livewire instanceof CreateCustomer ? $livewire->leadId : null,
                                ),
                                fn (?Customer $record, $livewire, Get $get): bool => self::panNeedsDuplicateCheck($record, $livewire, $get('pan_number')),
                            )

                            ->placeholder('ABCDE1234F')

                            // Important: disabled field must still be submitted
                            ->dehydrated(true)

                            ->disabled(
                                fn (?Customer $record, $livewire) => self::lockCallerFields($record)
                                    || self::isApprovedPanRequest($livewire)
                            )

                            ->suffixIcon('heroicon-m-arrow-path')

                            ->extraAttributes([
                                'wire:loading.class' => 'animate-spin',
                                'wire:target' => 'data.pan_number',
                            ])

                            ->helperText(function (Get $get) {

                                return match ($get('pan_status')) {

                                    'checking' => new HtmlString(
                                        '<span class="font-bold text-primary-600 text-sm">
                                        ⏳ Checking PAN...
                                    </span>'
                                    ),

                                    'available' => new HtmlString(
                                        '<span class="font-bold text-success-600 text-sm">
                                            ✅ PAN Available
                                        </span>'
                                    ),

                                    'exists' => new HtmlString(
                                        '<span class="font-bold text-danger-600 text-sm">
                                            ⚠️ Existing Customer Found
                                        </span>'
                                    ),

                                    'exists_lead' => new HtmlString(
                                        '<span class="font-bold text-danger-600 text-sm">
                                            ⚠️ Existing Lead Found
                                        </span>'
                                    ),

                                    default => null,
                                };
                            })

                            ->validationMessages([
                                'regex' => 'Please enter a valid PAN number like ABCDE1234F.',
                            ]),

                        // Fields that tidy their own value (names, amounts) sync on
                        // blur: sent on every keystroke, the tidied value came
                        // back over letters still being typed.
                        TextInput::make('customer_name')
                            ->label('Customer Name')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->extraInputAttributes(['style' => 'text-transform: capitalize'])
                            ->disabled(
                                fn (Get $get, ?Customer $record) => self::lockCallerFields($record)
                                    || self::hasPanConflict($get)
                            )
                            ->dehydrated(true)
                            ->afterStateUpdated(
                                fn ($state, callable $set) => $set('customer_name', Str::title($state))
                            ),

                        TextInput::make('mobile_no')
                            ->label('Mobile Number')
                            ->required()
                            ->tel()
                            ->live()
                            ->inputMode('numeric')
                            ->maxLength(10)
                            ->minLength(10)

                            ->afterStateUpdated(function ($state, callable $set, $livewire) {

                                // Keep only digits and limit to 10
                                $state = substr(
                                    preg_replace('/\D/', '', $state ?? ''),
                                    0,
                                    10
                                );

                                $set('mobile_no', $state);

                                // Validate once 10 digits are entered
                                if (strlen($state) === 10) {
                                    $livewire->validateOnly('data.mobile_no');
                                }
                            })

                            ->rules([
                                'required',
                                'digits:10',
                                'regex:/^[6-9]\d{9}$/',
                            ])

                            ->placeholder('9876543210')
                            ->prefix('+91')

                            ->validationMessages([
                                'required' => 'Mobile number is required.',
                                'digits' => 'Mobile number must be exactly 10 digits.',
                                'regex' => 'Please enter a valid Indian mobile number starting with 6, 7, 8, or 9.',
                            ])

                            ->disabled(
                                fn (Get $get, ?Customer $record) => self::lockCallerFields($record)
                                    || self::hasPanConflict($get)
                            )

                            // Important: submit even when disabled
                            ->dehydrated(true),

                        TextInput::make('email')
                            ->label('Email Address')
                            ->email()
                            ->required()
                            ->maxLength(255)

                            ->disabled(function (?Customer $record, Get $get): bool {

                                if (self::hasPanConflict($get)) {
                                    return true;
                                }

                                if (! $record) {
                                    return false;
                                }

                                return in_array($record->journey_status, [
                                    'approved',
                                    'sanctioned',
                                    'disbursal',
                                    'finalized',
                                ]);
                            })

                            ->dehydrated(true),

                        // TextInput::make('email')
                        //     ->label('Email Address')
                        //     ->email()
                        //     ->required()
                        //     ->maxLength(255)
                        //     // ->unique(
                        //     //     table: 'customers',
                        //     //     column: 'email',
                        //     //     ignoreRecord: true,
                        //     // )

                        //     ->disabled(function (?Customer $record, Get $get): bool {

                        //         if (self::hasPanConflict($get)) {
                        //             return true;
                        //         }

                        //         if (! $record) {
                        //             return false; // Creating a customer
                        //         }

                        //         // Lock email from Approval stage onwards
                        //         return in_array($record->journey_status, [
                        //             'approved',
                        //             'sanctioned',
                        //             'disbursal',
                        //             'finalized',
                        //         ]);
                        //     }),

                        Select::make('job_location')
                            ->label('Job Location')
                            // ->required()
                            ->searchable()
                            ->preload()
                            ->disabled(
                                fn (Get $get, ?Customer $record, $livewire) => self::lockCallerFields($record)
                                    || (
                                        self::hasPanConflict($get)
                                        && ! $livewire->isApprovedPanRequest
                                    )
                            )

                            ->options(fn () => City::query()->where('is_active', 1)->orderBy('city')->get()->pluck('city', 'city')),

                        Select::make('residence_location')
                            ->label('Residence Location')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->disabled(
                                fn (Get $get, ?Customer $record, $livewire) => self::lockCallerFields($record)
                                    || (
                                        self::hasPanConflict($get)
                                        && ! $livewire->isApprovedPanRequest
                                    )
                            )

                            ->options(fn () => City::query()->where('is_active', 1)->orderBy('city')->get()->mapWithKeys(fn ($item) => [$item->city => "{$item->city}, {$item->state}"])),

                        TextInput::make('salary')
                            ->label('Salary')
                            ->prefix('₹')
                            ->amountInWords()
                            ->live(onBlur: true)
                            // ->required()
                            ->required(
                                fn (Get $get) => $get('eligibility_status') === 'eligible'
                            )
                            ->formatStateUsing(fn ($state) => filled($state) ? indianCurrencyFormat($state) : null)
                            ->disabled(
                                fn (Get $get, ?Customer $record, $livewire) => self::lockCallerFields($record)
                                    || (
                                        self::hasPanConflict($get)
                                        && ! $livewire->isApprovedPanRequest
                                    )
                            )

                            ->afterStateUpdated(function ($state, callable $set) {
                                $value = preg_replace('/[^0-9]/', '', (string) $state);
                                if ($value !== '') {
                                    $set('salary', indianCurrencyFormat($value));
                                }
                            })
                            ->dehydrateStateUsing(fn ($state) => preg_replace('/[^0-9]/', '', (string) $state)),

                        Select::make('current_location')
                            ->label('Current Location')
                            ->required()
                            ->searchable()
                            ->preload()
                            ->disabled(
                                fn (Get $get, ?Customer $record, $livewire) => self::lockCallerFields($record)
                                    || (
                                        self::hasPanConflict($get)
                                        && ! $livewire->isApprovedPanRequest
                                    )
                            )

                            ->options(fn () => City::query()->where('is_active', 1)->orderBy('city')->get()->mapWithKeys(fn ($item) => [$item->city => "{$item->city}, {$item->state}"])),

                        Select::make('eligibility_status')
                            ->label('Eligibility')
                            ->required()
                            ->options([
                                'eligible' => 'Eligible',
                                'not_eligible' => 'Not Eligible',
                                'consent_pending' => 'Consent Pending',
                            ])
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                $set('eligibility_reason', null);

                                switch ($state) {

                                    case 'eligible':
                                        $set('journey_status', 'sfl');
                                        break;

                                    case 'not_eligible':
                                    case 'consent_pending':
                                        $set('journey_status', 'not_started');
                                        break;
                                }
                            })
                            // After creation eligibility only changes through the
                            // Eligibility section (CustomerEligibilityService), which
                            // enforces the lock/request rules and writes the log.
                            ->helperText(fn (string $operation): ?string => $operation === 'edit'
                                ? 'Change it from the Eligibility section above.'
                                : null)
                            ->disabled(fn (Get $get, string $operation, $livewire): bool => $operation === 'edit'
                                || (
                                    self::hasPanConflict($get)
                                    && ! $livewire->isApprovedPanRequest
                                )),

                        // Select::make('assign_to')
                        //     ->label('Assign To')
                        //     ->relationship('assignedTo', 'emp_name')
                        //     ->searchable()
                        //     ->required()
                        //     ->disabled(
                        //         fn(Get $get, ?Customer $record, $livewire): bool =>
                        //         self::lockCallerFields($record)
                        //             || (
                        //                 self::hasPanConflict($get)
                        //                 && ! $livewire->isApprovedPanRequest
                        //             )
                        //     )
                        //     ->default(fn() => auth()->user()->employee?->id)
                        //     ->preload()
                        //     ->nullable(),

                        // Select::make('assign_to')
                        //     ->label('Assign To')
                        //     ->relationship('assignedTo', 'emp_name')
                        //     ->searchable()
                        //     ->required()
                        //     ->default(fn() => auth()->user()->employee?->id)
                        //     ->disabled(function (): bool {
                        //         $designation = auth()->user()->employee?->designation;

                        //         return in_array($designation, [
                        //             Employee::DESIGNATION_MANAGER,
                        //             Employee::DESIGNATION_TEAM_LEADER,
                        //         ], true);
                        //     })
                        //     ->dehydrated(true)
                        //     ->preload()
                        //     ->nullable(),

                        Select::make('assign_to')
                            ->label('Assign To')
                            ->relationship('assignedTo', 'emp_name')
                            ->searchable()
                            ->required()
                            ->disabled(
                                fn (Get $get, ?Customer $record, $livewire): bool => self::lockCallerFields($record)
                                    || (
                                        self::hasPanConflict($get)
                                        && ! $livewire->isApprovedPanRequest
                                    )
                                    || (
                                        $livewire instanceof CreateCustomer
                                        && $livewire->isDirectCustomer
                                    )
                            )
                            ->default(fn () => auth()->user()->employee?->id)
                            ->dehydrated(true)
                            ->preload()
                            ->nullable(),

                        CustomerStatusFields::reason('eligibility_status', fn (string $operation): bool => $operation !== 'edit')
                            ->disabled(
                                fn (Get $get, string $operation, $livewire): bool => $operation === 'edit'
                                    || (self::hasPanConflict($get) && ! self::isApprovedPanRequest($livewire))
                            ),

                        // Not a column: it becomes the first line of the file's
                        // eligibility log (CreateCustomer::afterCreate).
                        Textarea::make('eligibility_remarks')
                            ->label('Eligibility Remarks')
                            ->rows(2)
                            ->maxLength(1000)
                            ->dehydrated(false)
                            ->visible(fn (Get $get, string $operation): bool => $operation === 'create' && filled($get('eligibility_status')))
                            ->disabled(fn (Get $get, $livewire): bool => self::hasPanConflict($get) && ! self::isApprovedPanRequest($livewire))
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->columnSpanFull()
                    ->disabled(
                        fn (string $operation): bool => $operation === 'edit'
                            && auth()->user()->hasRole('Employee')
                    ),

                // PIPELINE AREA: Dynamic Sequential Sections Layout Container
                Section::make('Application Progress Steps')
                    ->icon(Heroicon::OutlinedNumberedList)
                    ->visible(fn (?Customer $record): bool => ! auth()->user()->hasRole('Caller') || self::actsForOwner($record))
                    ->schema([

                        Placeholder::make('stage_history_timeline')
                            ->label('📋 Pipeline Audit Trail & Activity Logs')
                            ->columnSpanFull()
                            ->live()
                            ->content(function ($record, Get $get) {
                                $trackState = $get('journey_status');
                                $trackUnderwriting = $get('underwriting_status'); // Dono states ko bind kiya

                                if (! $record) {
                                    return new HtmlString('<p class="text-gray-400 text-sm">New registration—No history recorded yet.</p>');
                                }

                                // 'with('user')' se real-time user name fetch query crash nahi karegi
                                $activities = CustomerStageHistory::where('customer_id', $record->id)
                                    ->with('user')
                                    ->latest()
                                    ->get();

                                if ($activities->isEmpty()) {
                                    return new HtmlString('<p class="text-gray-400 text-sm">No state transitions caught yet.</p>');
                                }

                                $html = '<div class="space-y-3 mt-2 border-l-2 border-primary-500 pl-4">';
                                foreach ($activities as $log) {
                                    $html .= sprintf(
                                        '
                                    <div class="text-sm">
                                        <span class="font-semibold text-primary-600 dark:text-primary-400">%s</span>
                                        <span class="text-gray-500">changed to</span>
                                        <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-medium bg-gray-100 text-gray-800 dark:bg-gray-800 dark:text-gray-200">%s</span>
                                        <div class="text-xs text-gray-400 font-mono mt-0.5">%s by %s</div>
                                    </div>',
                                        e($log->stage_name),
                                        e(Str::headline($log->status_value)),
                                        e($log->created_at->format('d-M-Y h:i A')),
                                        e($log->user?->name ?? 'System')
                                    );
                                }
                                $html .= '</div>';

                                return new HtmlString($html);
                            }),

                        // STAGE 1: Journey Requirements (Always Visible for Admin/Manager)
                        Section::make('Journey Configuration')
                            ->icon(Heroicon::OutlinedCog6Tooth)
                            ->visible(
                                fn (?Customer $record): bool => auth()->user()->employee?->designation !== Employee::DESIGNATION_CALLER
                                    || self::actsForOwner($record, JourneyModule::DocumentVerification, JourneyModule::Approval)
                            )
                            ->schema([

                                TextInput::make('company_category')
                                    ->label('Company Name')
                                    ->maxLength(255)
                                    ->live(onBlur: true)
                                    ->extraInputAttributes(['style' => 'text-transform: capitalize'])
                                    ->required(
                                        fn (Get $get) => auth()->user()->hasAnyRole([
                                            'Admin',
                                            'Manager',
                                            'Team Leader',
                                            'Cluster Manager',
                                            'Business Head',
                                        ]) && $get('eligibility_status') === 'eligible'
                                    )
                                    ->afterStateUpdated(fn ($state, callable $set) => $set('company_category', Str::title($state)))
                                    ->disabled(fn (?Customer $record) => self::lockAfterFilled($record, 'company_category')),

                                Select::make('loan_applied')
                                    ->label('Loan Type')
                                    ->options([
                                        'personal_loan' => 'Personal Loan',
                                        'business_loan' => 'Business Loan',
                                        'home_loan' => 'Home Loan',
                                        'car_loan' => 'Car Loan',
                                        'education_loan' => 'Education Loan',
                                        'gold_loan' => 'Gold Loan',
                                        'lap' => 'Loan Against Property',
                                        'credit_card' => 'Credit Card',
                                        'overdraft' => 'Overdraft',
                                        'other' => 'Other',
                                    ])
                                    ->searchable()
                                    ->preload()
                                    ->required(
                                        fn (Get $get) => auth()->user()->hasAnyRole([
                                            'Admin',
                                            'Manager',
                                            'Team Leader',
                                            'Cluster Manager',
                                            'Business Head',
                                        ])
                                            && $get('eligibility_status') === 'eligible'
                                    )
                                    ->live()

                                    // Existing normal lock + approved PAN request lock
                                    ->disabled(
                                        fn (Get $get, ?Customer $record, $livewire): bool => self::lockAfterFilled($record, 'loan_applied')
                                            || self::isApprovedPanRequest($livewire)
                                    )

                                    // Important: submit the value even though it is disabled
                                    ->dehydrated(true),

                                TextInput::make('other_loan_applied')
                                    ->label('Other Loan Type')
                                    ->visible(fn (Get $get): bool => $get('loan_applied') === 'other')
                                    // ->required(fn(Get $get): bool => $get('loan_applied') === 'other')
                                    ->required(fn (Get $get) => auth()->user()->hasAnyRole([
                                        'Admin',
                                        'Manager',
                                        'Team Leader',
                                    ])
                                        && $get('loan_applied') === 'other')
                                    ->maxLength(255),

                                Select::make('bank_eligible_for')
                                    ->label('Bank Eligible For')
                                    ->options($banks)
                                    ->searchable()
                                    ->preload()
                                    ->required(
                                        fn (Get $get) => auth()->user()->hasAnyRole([
                                            'Admin',
                                            'Manager',
                                            'Team Leader',
                                            'Cluster Manager',
                                            'Business Head',
                                        ]) && $get('eligibility_status') === 'eligible'
                                    )
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set, ?string $state, ?string $old): void {
                                        // Keep the approval bank following the SFL bank until someone picks a different one.
                                        if (blank($get('sanctioned_bank')) || $get('sanctioned_bank') === $old) {
                                            $set('sanctioned_bank', $state);
                                        }
                                    })
                                    ->disabled(fn (?Customer $record) => self::lockAfterFilled($record, 'bank_eligible_for')),

                                TextInput::make('other_bank_eligible_for')
                                    ->label('Other Bank Name')
                                    ->maxLength(255)
                                    ->visible(fn (Get $get): bool => $get('bank_eligible_for') === 'Other')
                                    ->required(fn (Get $get): bool => $get('bank_eligible_for') === 'Other')
                                    ->required(fn (Get $get) => auth()->user()->hasAnyRole(['Admin', 'Manager', 'Team Leader'])
                                        && $get('bank_eligible_for') === 'other'),

                                // Displaying Status as a clean read-only text input instead of manual choice dropdown
                                TextInput::make('journey_status')
                                    ->label('Application Stage')
                                    ->default('sfl')
                                    ->disabled()
                                    ->dehydrated()
                                    ->extraAttributes(['class' => 'font-bold text-primary-600']),
                            ])
                            ->columns(2)
                            ->columnSpanFull(),

                        // ---------------- PROGRESSIVE STEP 1: SFL SECTION ----------------
                        Section::make('Step 1: SFL (Source File Logging)')
                            ->icon(Heroicon::OutlinedFolderPlus)
                            ->schema([

                                TextInput::make('application_no')
                                    ->label('Application No')
                                    ->maxLength(255)
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['sfl', 'underwriting', 'approved', 'sanctioned', 'not_approved', 'dropped', 'carry_forward']))
                                    ->dehydrated(),

                                TextInput::make('lan_no')
                                    ->label('Loan Account Number')
                                    ->maxLength(255)
                                    ->required()

                                    // Fix: Agli stages me yeh field non-editable ho jaye par data visible rahe
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'lan_no', self::PAST_SFL))
                                    ->dehydrated(),

                                TextInput::make('eligible_loan_amount')
                                    ->label('Eligible Loan Amount')
                                    ->prefix('₹')
                                    ->amountInWords()
                                    ->live(onBlur: true)
                                    ->formatStateUsing(fn ($state) => filled($state) ? indianCurrencyFormat($state) : null)
                                    ->afterStateUpdated(function ($state, callable $set) {
                                        $value = preg_replace('/[^0-9]/', '', (string) $state);

                                        if ($value !== '') {
                                            $set('eligible_loan_amount', indianCurrencyFormat($value));
                                        }
                                    })
                                    ->required(fn (Get $get) => $get('eligibility_status') === 'eligible')
                                    // ->dehydrateStateUsing(fn ($state) => preg_replace('/[^0-9]/', '', (string) $state))
                                    ->dehydrateStateUsing(function ($state) {
                                        $value = preg_replace('/[^0-9]/', '', (string) $state);

                                        return $value !== '' ? $value : null;
                                    })
                                    ->disabled(
                                        fn (Get $get, ?Customer $record): bool => $get('eligibility_status') !== 'eligible'
                                            || self::lockedPastStep($get, $record, 'eligible_loan_amount', self::PAST_SFL)
                                    )
                                    ->dehydrated(),

                                Select::make('documentation_status')
                                    ->label('Documentation Status')
                                    ->options([
                                        'pending' => 'Pending',
                                        'complete' => 'Complete',
                                    ])
                                    ->live()
                                    ->afterStateUpdated(fn (callable $set) => $set('documentation_reason', null))
                                    // ->required()
                                    ->required(fn (Get $get) => $get('eligibility_status') === 'eligible')
                                    // Fix: Underwriting ya uske aage selection freeze ho jaye
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'documentation_status', self::PAST_SFL))
                                    ->dehydrated(),

                                CustomerStatusFields::reason('documentation_status', fn (Get $get): bool => $get('journey_status') === 'sfl')
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'documentation_reason', self::PAST_SFL))
                                    ->dehydrated(),

                                CheckboxList::make('pending_document')
                                    ->label('Pending Documents Checklist')
                                    ->options([
                                        'aadhaar_card' => 'AADHAR Card',
                                        'current_address_proof' => 'Current Address Proof',
                                        'electricity_bill' => 'Electricity Bill',
                                        'bank_statement' => 'Bank Statement',
                                        'form_26as' => 'Form 26AS',
                                        'photo' => 'Photo',
                                        'payslip' => 'Payslip',
                                        'soa_repayment_schedule' => 'SOA / Repayment Schedule',
                                        'other' => 'Other',
                                    ])
                                    ->columns(2)
                                    ->bulkToggleable()
                                    ->searchable()
                                    ->visible(fn (Get $get): bool => strtolower((string) $get('documentation_status')) === 'pending')
                                    ->required(fn (Get $get): bool => strtolower((string) $get('documentation_status')) === 'pending')
                                    // Fix: Lock checkbox list when moved ahead
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'pending_document', self::PAST_SFL))
                                    ->dehydrated(),

                                Textarea::make('sfl_remarks')
                                    ->label('SFL Remarks')
                                    ->rows(2)
                                    ->columnSpanFull()
                                    ->required()
                                    // Fix: Underwriting ya uske aage remarks non-editable ho jaye
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'sfl_remarks', self::PAST_SFL))
                                    ->dehydrated(),

                                Hidden::make('underwriting_status')
                                    ->default(null)
                                    ->dehydrated(true),

                                Placeholder::make('sfl_promotion_trigger')
                                    ->label('')
                                    ->visible(function (Get $get): bool {
                                        $journeyStatus = $get('journey_status');

                                        return filled($journeyStatus)
                                            && strtolower((string) $journeyStatus) === 'sfl' // not_started
                                            && strtolower((string) $get('documentation_status')) === 'complete';
                                    })
                                    ->hintAction(

                                        FormAction::make('promote_to_underwriting')
                                            ->label('Verify & Move to Underwriting')
                                            ->icon('heroicon-m-arrow-right-circle')
                                            ->color('success')

                                            ->requiresConfirmation()

                                            ->modalHeading('Move to Underwriting?')
                                            ->modalDescription('Are you sure you want to move this customer to the Underwriting stage? Once moved, the SFL section will become read-only.')
                                            ->modalSubmitActionLabel('Yes, Proceed')
                                            ->modalCancelActionLabel('Cancel')

                                            ->action(function (?Customer $record, callable $set) {

                                                if (! $record) {
                                                    return;
                                                }

                                                $record = CustomerJourneyService::moveToUnderwriting($record);

                                                $set('journey_status', $record->journey_status);
                                                $set('underwriting_status', $record->underwriting_status);

                                                Notification::make()
                                                    ->title('Stage will be changed after you click Save Changes.')
                                                    ->success()
                                                    ->send();
                                            })

                                    ),

                            ])
                            ->columns(2)
                            ->visible(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['underwriting', 'approved', 'sanctioned', 'sfl', 'not_approved', 'dropped', 'carry_forward'])),

                        // ---------------- PROGRESSIVE STEP 2: UNDERWRITING SECTION ----------------

                        // Locked box by box (not the whole section), so a box an
                        // older file left empty can still be filled after approval.
                        Section::make('Step 2: Underwriting Analysis')
                            ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
                            ->schema([
                                Select::make('underwriting_status')
                                    ->label('Underwriting Status Decision')
                                    ->options([
                                        'in_process' => 'In Process',
                                        'approved' => 'Approved',
                                        'rejected' => 'Rejected',
                                    ])
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), self::PAST_UNDERWRITING, true))
                                    ->live()
                                    ->afterStateUpdated(fn (callable $set) => $set('underwriting_reason', null))
                                    ->required(function (Get $get) {
                                        return auth()->user()->hasAnyRole(['Admin', 'Team Leader', 'Manager', 'Cluster Manager', 'Business Head', OtherBankSupportService::ROLE])
                                            && $get('documentation_status') === 'complete';
                                    }),
                                // ->required(fn(Get $get) => $get('documentation_status') === 'complete'),

                                CustomerStatusFields::reason('underwriting_status', fn (Get $get): bool => $get('journey_status') === 'underwriting')
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'underwriting_reason', self::PAST_UNDERWRITING))
                                    ->dehydrated(),

                                DatePicker::make('approval_date')
                                    ->displayFormat('d F Y')
                                    ->maxDate(now())
                                    ->native(false)
                                    ->suffixIcon('heroicon-m-calendar')
                                    ->visible(fn (Get $get) => $get('underwriting_status') === 'approved')
                                    ->required(fn (Get $get) => $get('underwriting_status') === 'approved')
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'approval_date', self::PAST_UNDERWRITING))
                                    ->dehydrated(true)
                                    ->label('Approval Date'),

                                Textarea::make('underwriting_remarks')
                                    ->label('Underwriting Remarks')
                                    ->rows(2)
                                    ->required()
                                    ->columnSpanFull()
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'underwriting_remarks', self::PAST_UNDERWRITING))
                                    ->dehydrated(),

                            ])
                            ->columns(2)
                            ->visible(function (Get $get, ?Customer $record): bool {
                                $journeyStatus = strtolower((string) $get('journey_status'));

                                return (! auth()->user()->hasRole('Caller') || self::actsForOwner($record, JourneyModule::Approval))
                                    && (
                                        in_array($journeyStatus, [
                                            'underwriting',
                                            'approved',
                                            'sanctioned',
                                            'not_approved',
                                            'dropped',
                                            'carry_forward',
                                        ])
                                        || (
                                            $journeyStatus === 'sfl'
                                            && filled($get('underwriting_status'))
                                        )
                                    );
                            }),

                        // ---------------- PROGRESSIVE STEP 3: APPROVAL SECTION ----------------
                        Section::make('Step 3: Credit Approval Information')
                            ->icon(Heroicon::OutlinedCheckBadge)
                            ->schema([
                                TextInput::make('approved_loan_amount')
                                    ->label('Approved Sanctioned Amount')
                                    ->prefix('₹')
                                    ->amountInWords()
                                    ->live(onBlur: true)
                                    ->formatStateUsing(fn ($state) => filled($state) ? indianCurrencyFormat($state) : null)
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'approved_loan_amount', self::PAST_UNDERWRITING))
                                    ->afterStateUpdated(function ($state, callable $set) {
                                        $value = preg_replace('/[^0-9]/', '', (string) $state);
                                        if ($value !== '') {
                                            $set('approved_loan_amount', indianCurrencyFormat($value));
                                        }
                                    })
                                    ->dehydrateStateUsing(fn ($state) => preg_replace('/[^0-9]/', '', (string) $state))
                                    ->dehydrated(true)
                                    ->required(),

                                Select::make('sanctioned_bank')
                                    ->label('Final Sanctioned Issuing Bank')
                                    ->options(array_merge($banks, [
                                        'other' => 'Other',
                                    ]))
                                    ->required()
                                    ->searchable()
                                    ->helperText('Pre-selected from the bank chosen at SFL.')
                                    ->afterStateHydrated(function (Select $component, ?string $state, Get $get): void {
                                        if (blank($state) && filled($get('bank_eligible_for'))) {
                                            $component->state($get('bank_eligible_for'));
                                        }
                                    })
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'sanctioned_bank', self::PAST_UNDERWRITING))
                                    ->dehydrated(true)
                                    ->live(),

                                Hidden::make('credit_approval_completed')
                                    ->dehydrated(true),

                                TextInput::make('other_sanctioned_bank')
                                    ->label('Enter Bank Name')
                                    ->visible(fn ($get) => $get('sanctioned_bank') === 'other')
                                    ->required(fn ($get) => $get('sanctioned_bank') === 'other')
                                    ->live(onBlur: true)
                                    ->extraInputAttributes(['style' => 'text-transform: capitalize'])
                                    ->dehydrated(true)
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'other_sanctioned_bank', self::PAST_UNDERWRITING))
                                    ->afterStateUpdated(fn ($state, callable $set) => $set('other_sanctioned_bank', Str::title($state)))
                                    ->maxLength(255),

                                Textarea::make('approved_remarks')
                                    ->label('Approved Credit Remarks')
                                    ->rows(2)
                                    ->required()
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'approved_remarks', self::PAST_UNDERWRITING))
                                    ->dehydrated(true)
                                    ->columnSpanFull(),

                                Placeholder::make('underwriting_actions')
                                    ->label('')
                                    ->visible(fn (Get $get): bool => strtolower((string) $get('journey_status')) === 'underwriting')
                                    ->hintActions([
                                        FormAction::make('promote_to_approval')
                                            ->label('Approve & Move to Credit Approval')
                                            ->visible(
                                                fn (Get $get) => $get('underwriting_status') === 'approved'
                                            )
                                            ->icon('heroicon-m-check-badge')
                                            ->color('success')
                                            ->requiresConfirmation()
                                            // Empty Step 2 / Step 3 boxes are flagged before the
                                            // confirmation opens; the file does not move.
                                            ->mountUsing(function (Component $component, ?Customer $record, Get $get): void {
                                                if ($record) {
                                                    self::refuseIncompleteStep($component, fn () => CustomerJourneyService::ensureReadyForApproval($record, self::approvalStepData($get)));
                                                }
                                            })
                                            // FIX 2: Added $set utility layer
                                            ->action(function (?Model $record, callable $set, Get $get) {

                                                if (! $record) {
                                                    return;
                                                }

                                                try {
                                                    $record = CustomerJourneyService::approve($record, self::approvalStepData($get));
                                                } catch (ValidationException $exception) {
                                                    Notification::make()
                                                        ->danger()
                                                        ->title($exception->getMessage())
                                                        ->send();

                                                    return;
                                                }

                                                $set('journey_status', $record->journey_status);

                                                // $set('journey_status', $record->journey_status);
                                                // $set('underwriting_status', $record->underwriting_status);

                                                Notification::make()
                                                    ->success()
                                                    ->title('Click "Save Changes" to complete this stage.')
                                                    ->send();
                                            }),
                                    ]),
                            ])
                            ->columns(2)
                            ->visible(function (Get $get, ?Customer $record): bool {

                                return (
                                    auth()->user()->hasAnyRole(['Admin', 'Team Leader', 'Manager', 'Cluster Manager', 'Business Head', OtherBankSupportService::ROLE])
                                    || self::actsForOwner($record, JourneyModule::Approval, JourneyModule::BankProcessing)
                                )
                                    && (
                                        in_array(
                                            strtolower((string) $get('journey_status')),
                                            ['approved', 'sanctioned', 'dropped', 'carry_forward']
                                        )
                                        || (
                                            strtolower((string) $get('journey_status')) === 'underwriting'
                                            && strtolower((string) $get('underwriting_status')) === 'approved'
                                        )
                                    );
                            })
                            // Each box locks itself once filled (lockedPastStep), so a
                            // box an older file left empty can still be filled.
                            ->dehydrated(),

                        // ---------------- PROGRESSIVE STEP 4: DISBURSED SECTION ----------------
                        Section::make('Step 4: Disbursal Payouts & Close')
                            ->icon(Heroicon::OutlinedBanknotes)
                            // ->disabled(fn(Get $get) => (bool) $get('disbursal_finalized'))

                            ->schema([

                                Select::make('disbursal_status')
                                    ->label('Disbursal Status')
                                    ->options([
                                        'disbursed' => 'Disbursed',
                                        'carry_forward' => 'Carry Forward',
                                        'dropped' => 'Dropped',
                                        'on_hold' => 'On Hold',
                                    ])
                                    ->live()
                                    ->afterStateUpdated(fn (callable $set) => $set('disbursal_reason', null))
                                    ->dehydrated(true)
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped']))
                                    ->required(),

                                CustomerStatusFields::reason('disbursal_status', fn (Get $get): bool => in_array($get('journey_status'), ['approved', 'carry_forward'], true))
                                    ->disabled(fn (Get $get, ?Customer $record): bool => self::lockedPastStep($get, $record, 'disbursal_reason', ['sanctioned', 'not_approved', 'dropped']))
                                    ->dehydrated(),

                                DatePicker::make('disbursal_date')
                                    ->label('Disbursal Date')
                                    ->displayFormat('d F Y')
                                    ->native(false)
                                    ->dehydrated(true)
                                    ->suffixIcon('heroicon-m-calendar')
                                    ->maxDate(today())
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped']))
                                    ->visible(fn (Get $get) => $get('disbursal_status') === 'disbursed')
                                    ->required(fn (Get $get) => $get('disbursal_status') === 'disbursed'),

                                Select::make('channel')
                                    ->label('Channel Name')
                                    ->options([
                                        'finance_buddha' => 'Finance Buddha',
                                        'profin_care' => 'Profin Care',
                                        'rare_crome' => 'Rare Crome',
                                        'ruloans' => 'Ruloans',
                                        'fast_credit' => 'Fast Credit',
                                        'kms_finbud' => 'KMS Finbud',
                                    ])
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped']))
                                    ->dehydrated(true)
                                    ->required()
                                    ->visible(
                                        fn (Get $get) => in_array($get('disbursal_status'), [
                                            'disbursed',
                                            // 'carry_forward',
                                            'dropped',
                                        ])
                                    ),
                                // ->visible(fn(Get $get) => $get('disbursal_status') === 'disbursed'),

                                TextInput::make('sanctioned_loan_amount')
                                    ->label('Final Net Disbursed Loan Amount')
                                    ->prefix('₹')
                                    ->amountInWords()
                                    ->live(onBlur: true)
                                    ->dehydrated(true)
                                    ->formatStateUsing(fn ($state) => filled($state) ? indianCurrencyFormat($state) : null)
                                    ->afterStateUpdated(function ($state, callable $set) {
                                        $value = preg_replace('/[^0-9]/', '', (string) $state);

                                        if ($value !== '') {
                                            $set('sanctioned_loan_amount', indianCurrencyFormat($value));
                                        }
                                    })
                                    ->dehydrateStateUsing(fn ($state) => preg_replace('/[^0-9]/', '', (string) $state))
                                    ->visible(fn (Get $get) => $get('disbursal_status') === 'disbursed')
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped']))
                                    ->required(fn (Get $get) => $get('disbursal_status') === 'disbursed'),

                                // The declaration decides whether a cashback form is
                                // needed; the amount is never typed here — it follows
                                // the file's cashback form (CustomerCashbackService),
                                // and only the Admin changes it after approval.
                                Radio::make('cashback_option')
                                    ->label('Cashback declaration')
                                    ->options(CashbackType::declarationOptions())
                                    ->inline()
                                    ->live()
                                    ->dehydrated(true)
                                    ->required(fn (Get $get): bool => $get('disbursal_status') === 'disbursed')
                                    ->helperText(fn (Get $get): ?string => CashbackType::tryFrom((string) $get('cashback_option'))?->needsForm()
                                        ? 'Fill the cashback form (button on the amount below, or the Cashback section on the file) before finalizing — it goes to the Manager and Admin for approval.'
                                        : null)
                                    ->disabled(fn (Get $get, ?Customer $record): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped'])
                                        || ($record !== null && app(CustomerCashbackService::class)->hasLiveForms($record)))
                                    ->visible(fn (Get $get) => $get('disbursal_status') === 'disbursed')
                                    ->columnSpanFull(),

                                TextInput::make('cashback')
                                    ->label('Cashback amount')
                                    ->prefix('₹')
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->formatStateUsing(fn ($state) => filled($state) ? indianNumberFormat($state) : '0')
                                    ->helperText(fn (?Customer $record): string => self::cashbackFormStatus($record))
                                    ->hintActions([
                                        CustomerCashbackSection::fillAction('fillCashbackFormStep4', CashbackType::Cashback)
                                            ->visible(fn (Get $get, ?Customer $record): bool => $get('cashback_option') === CashbackType::Cashback->value
                                                && $record !== null
                                                && app(CustomerCashbackService::class)->canRaiseOn(Filament::auth()->user(), $record)),
                                        CustomerCashbackSection::fillAction('fillExpectedCashbackFormStep4', CashbackType::Expected)
                                            ->label('Fill expected cashback form')
                                            ->visible(fn (Get $get, ?Customer $record): bool => $get('cashback_option') === CashbackType::Expected->value
                                                && $record !== null
                                                && app(CustomerCashbackService::class)->canRaiseOn(Filament::auth()->user(), $record)),
                                    ])
                                    ->visible(fn (Get $get) => $get('disbursal_status') === 'disbursed'
                                        && (CashbackType::tryFrom((string) $get('cashback_option'))?->needsForm() ?? filled($get('cashback')))),

                                TextInput::make('subvention')
                                    ->label('Subvention Fees')
                                    ->prefix('₹')
                                    ->amountInWords()
                                    ->required(fn (?Customer $record): bool => self::subventionFromCashbackForms($record) === null)
                                    ->helperText(fn (?Customer $record): ?string => self::subventionFromCashbackForms($record) !== null
                                        ? 'Declared on the case\'s cashback form — a new cashback form changes it; a rejected one puts the earlier figure back.'
                                        : null)
                                    ->live(onBlur: true)
                                    ->formatStateUsing(fn ($state) => filled($state) ? indianCurrencyFormat($state) : null)
                                    ->afterStateUpdated(function ($state, callable $set) {
                                        $value = preg_replace('/[^0-9]/', '', (string) $state);

                                        if ($value !== '') {
                                            $set('subvention', indianCurrencyFormat($value));
                                        }
                                    })
                                    ->dehydrateStateUsing(fn ($state) => preg_replace('/[^0-9]/', '', (string) $state))
                                    ->disabled(fn (Get $get, ?Customer $record): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped'])
                                        || self::subventionFromCashbackForms($record) !== null)
                                    ->visible(fn (Get $get) => $get('disbursal_status') === 'disbursed'),

                                TextInput::make('docking')
                                    ->label('Docking Charges')
                                    ->prefix('₹')
                                    ->amountInWords()
                                    ->live(onBlur: true)
                                    ->formatStateUsing(fn ($state) => filled($state) ? indianCurrencyFormat($state) : null)
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped']))
                                    ->required()
                                    ->afterStateUpdated(function ($state, callable $set) {
                                        $value = preg_replace('/[^0-9]/', '', (string) $state);

                                        if ($value !== '') {
                                            $set('docking', indianCurrencyFormat($value));
                                        }
                                    })
                                    ->dehydrateStateUsing(fn ($state) => preg_replace('/[^0-9]/', '', (string) $state))
                                    ->visible(
                                        fn (Get $get) => $get('disbursal_status') === 'disbursed'
                                            && auth()->user()?->hasRole('Admin')
                                    ),

                                DatePicker::make('carry_forward_date')
                                    ->label('Carry Forward Date')
                                    ->displayFormat('d F Y')
                                    ->native(false)
                                    ->dehydrated(true)
                                    ->suffixIcon('heroicon-m-calendar')
                                    ->minDate(today()) // Today and future dates only
                                    ->disabled(fn (Get $get): bool => in_array(
                                        strtolower((string) $get('journey_status')),
                                        ['sanctioned', 'not_approved', 'dropped', 'carry_forward']
                                    ))
                                    ->visible(fn (Get $get) => $get('disbursal_status') === 'carry_forward')
                                    ->required(fn (Get $get) => $get('disbursal_status') === 'carry_forward'),

                                Textarea::make('sanctioned_remarks')
                                    ->label('Final Disbursal Remarks')
                                    ->rows(2)
                                    ->disabled(fn (Get $get): bool => in_array(strtolower((string) $get('journey_status')), ['sanctioned', 'not_approved', 'dropped']))
                                    ->columnSpanFull()
                                    ->required(),

                                Hidden::make('disbursal_finalized')
                                    ->dehydrated(true),

                                Placeholder::make('disbursal_actions')
                                    ->label('')
                                    ->visible(
                                        fn (Get $get, ?Customer $record): bool => ! $get('disbursal_finalized')
                                            && $get('disbursal_status') === 'disbursed'
                                            && self::canWorkDisbursal($record)
                                    )
                                    ->hintAction(

                                        FormAction::make('finalize_disbursal')
                                            ->label('Finalize Disbursal')
                                            ->icon('heroicon-m-check-circle')
                                            ->color('success')
                                            ->requiresConfirmation()
                                            // Empty Step 4 boxes are flagged before the
                                            // confirmation opens; the file does not move.
                                            ->mountUsing(function (Component $component, ?Customer $record, Get $get): void {
                                                if ($record) {
                                                    self::refuseIncompleteStep($component, fn () => CustomerJourneyService::ensureReadyForDisbursal($record, self::disbursalStepData($get)));
                                                }
                                            })
                                            ->action(function (?Model $record, callable $set, Get $get) {

                                                if (! $record) {
                                                    return;
                                                }

                                                // A declared cashback needs its form first;
                                                // sanction() refuses and says so.
                                                try {
                                                    $record = CustomerJourneyService::sanction($record, self::disbursalStepData($get));
                                                } catch (ValidationException $exception) {
                                                    Notification::make()
                                                        ->danger()
                                                        ->title($exception->getMessage())
                                                        ->send();

                                                    return;
                                                }

                                                $set('cashback', filled($record->cashback) ? indianNumberFormat($record->cashback) : '0');
                                                // $record = CustomerJourneyService::finalize($record,$data);

                                                $set('journey_status', $record->journey_status);
                                                // $set('disbursal_finalized', true);

                                                Notification::make()
                                                    ->success()
                                                    ->title('Disbursal status updated successfully.')
                                                    ->send();

                                                //    $set('disbursal_finalized', true);

                                                // return redirect()->to(
                                                //     \App\Filament\Resources\Customers\CustomerResource::getUrl('index')
                                                // );
                                            })
                                    ),
                            ])

                            ->columns(2)
                            ->visible(
                                fn (Get $get, ?Customer $record) => self::canWorkDisbursal($record)
                                    && (
                                        ($get('credit_approval_completed') ?? false)
                                        || in_array(
                                            strtolower((string) $get('journey_status')),
                                            [
                                                'sanctioned',
                                                'disbursal_documents',
                                                'carry_forward',
                                                'dropped',
                                                'approved',
                                                'disbursed',
                                            ]
                                        )
                                    )
                            ),

                        Section::make('Disbursal Documents')
                            ->icon(Heroicon::OutlinedPaperClip)
                            ->schema([

                                Hidden::make('documents_submitted')
                                    ->live()
                                    ->dehydrated()
                                    ->default(fn (?Model $record) => $record?->documents_submitted ?? false)
                                    ->formatStateUsing(
                                        fn ($state, ?Model $record) => $state ?: ($record?->documents_submitted ?? false)
                                    ),

                                // FileUpload::make('disbursal_pdf')
                                //     ->disk('public')
                                //     ->directory('disbursal-documents')
                                //     ->multiple()
                                //     ->appendFiles()              // Keep old files and append new ones
                                //     ->openable()
                                //     ->downloadable()

                                //     // Prevent removing uploaded files after document submission
                                //     ->deletable(fn (?Customer $record) => ! ($record?->documents_submitted ?? false))

                                //     // Optional: Prevent reordering after submission
                                //     ->reorderable(fn (?Customer $record) => ! ($record?->documents_submitted ?? false))

                                //     ->rules([
                                //         function ($attribute, $value, $fail) {
                                //             if (is_array($value)) {
                                //                 foreach ($value as $file) {
                                //                     if ($file instanceof TemporaryUploadedFile) {
                                //                         if ($file->getMimeType() !== 'application/pdf') {
                                //                             $fail('Only PDF files are allowed.');
                                //                         }
                                //                     }
                                //                 }
                                //             }
                                //         },
                                //     ]),

                                // FileUpload::make('disbursal_pdf')
                                //     ->label('Upload Disbursal Documents')
                                //     ->disk('public')
                                //     ->directory('disbursal-documents')
                                //     ->multiple()
                                //     ->appendFiles()
                                //     ->openable()
                                //     ->downloadable()

                                //     // Existing saved files can NEVER be removed.
                                //     ->deletable(fn(?Customer $record) => ! filled($record?->disbursal_pdf))

                                //     // Existing saved files cannot be reordered.
                                //     ->reorderable(false)

                                //     // Allow PDF and JPEG/JPG.
                                //     ->acceptedFileTypes([
                                //         'application/pdf',
                                //         'image/jpeg',
                                //     ])

                                //     ->rules([
                                //         'array',
                                //         'max:100',
                                //     ])
                                //     ->itemRules([
                                //         'mimes:pdf,jpg,jpeg',
                                //         'max:512000',
                                //     ]),

                                // FileUpload::make('disbursal_pdf')
                                //     ->label('Upload Disbursal Documents')
                                //     ->disk('public')
                                //     ->directory('disbursal-documents')
                                //     ->multiple()
                                //     ->appendFiles()
                                //     ->openable()
                                //     ->downloadable()

                                //     // Existing saved files can NEVER be removed.
                                //     ->deletable(fn(?Customer $record) => ! filled($record?->disbursal_pdf))

                                //     // Existing saved files cannot be reordered.
                                //     ->reorderable(false)

                                //     // Allow PDF and JPEG/JPG
                                //     ->acceptedFileTypes([
                                //         'application/pdf',
                                //         'image/jpeg',
                                //     ])

                                //     // Max file size per item in kilobytes (512000 KB = ~500 MB)
                                //     ->maxSize(512000)

                                //     // Array-level rules (e.g. max number of files)
                                //     ->rules([
                                //         'array',
                                //         'max:100',
                                //     ]),

                                // FileUpload::make('disbursal_pdf')
                                //     ->label('Upload Disbursal Documents')
                                //     ->disk('public')
                                //     ->directory('disbursal-documents')
                                //     ->multiple()
                                //     ->appendFiles()
                                //     ->openable()
                                //     ->downloadable()

                                //     // Existing saved files cannot be removed
                                //     ->deletable(fn(?Customer $record) => ! filled($record?->disbursal_pdf))

                                //     ->reorderable(false)

                                //     ->acceptedFileTypes([
                                //         'application/pdf',
                                //         'image/jpeg',
                                //         'image/jpg',
                                //     ])

                                //     ->maxSize(512000)

                                //     ->dehydrated(true),

                                // FileUpload::make('disbursal_pdf')
                                //     ->label('Upload Disbursal Documents')
                                //     ->disk('public')
                                //     ->directory('disbursal-documents')
                                //     ->multiple()
                                //     ->appendFiles()
                                //     ->openable()
                                //     ->downloadable()

                                //     // Existing saved files cannot be removed
                                //     ->deletable(fn(?Customer $record) => ! filled($record?->disbursal_pdf))

                                //     ->reorderable(false)

                                //     ->acceptedFileTypes([
                                //         'application/pdf',
                                //         'image/jpeg',
                                //         'image/jpg',
                                //     ])

                                //     ->maxSize(512000)

                                //     ->dehydrated(true),

                                // FileUpload::make('disbursal_pdf')
                                //     ->label('Upload Disbursal Documents')
                                //     ->disk('public')
                                //     ->directory('disbursal-documents')
                                //     ->multiple()
                                //     ->appendFiles()
                                //     ->openable()
                                //     ->downloadable()

                                //     // Existing saved files cannot be removed
                                //     ->deletable(fn(?Customer $record) => ! filled($record?->disbursal_pdf))

                                //     ->reorderable(false)

                                //     ->acceptedFileTypes([
                                //         'application/pdf',
                                //         'image/jpeg',
                                //         'image/jpg',
                                //     ])

                                //     ->maxSize(512000)

                                //     ->rules([
                                //         function ($attribute, $value, $fail) {

                                //             $files = is_array($value) ? $value : [$value];

                                //             // Only check NEW uploads.
                                //             $hasNewUpload = collect($files)->contains(
                                //                 fn($file) => $file instanceof TemporaryUploadedFile
                                //             );

                                //             if (! $hasNewUpload) {
                                //                 return;
                                //             }

                                //             // New file exists but Submit Documents was not clicked.
                                //             if (! request()->input('data.documents_submitted')) {
                                //                 $fail(
                                //                     'Please click "Submit Documents" before saving the customer.'
                                //                 );
                                //             }
                                //         },
                                //     ])

                                //     ->dehydrated(true),

                                FileUpload::make('disbursal_pdf')
                                    ->label('Upload Disbursal Documents')
                                    ->disk('public')
                                    ->directory('disbursal-documents')
                                    ->multiple()
                                    ->appendFiles()
                                    ->openable()
                                    ->downloadable()

                                    // Existing saved files cannot be removed
                                    ->deletable(fn (?Customer $record) => ! filled($record?->disbursal_pdf))

                                    ->reorderable(false)

                                    ->acceptedFileTypes([
                                        'application/pdf',
                                        'image/jpeg',
                                        'image/jpg',
                                    ])

                                    ->maxSize(512000)

                                    ->live()

                                    // IMPORTANT:
                                    // Whenever a NEW file is uploaded, force the user
                                    // to click Submit Documents again before Save.
                                    ->afterStateUpdated(function ($state, Set $set) {

                                        $files = is_array($state) ? $state : [$state];

                                        $hasNewUpload = collect($files)->contains(
                                            fn ($file) => $file instanceof TemporaryUploadedFile
                                        );

                                        if ($hasNewUpload) {
                                            $set('documents_submitted', false);
                                        }
                                    })

                                    ->rules([
                                        function (Get $get) {
                                            return function ($attribute, $value, $fail) use ($get) {

                                                $files = is_array($value) ? $value : [$value];

                                                $hasNewUpload = collect($files)->contains(
                                                    fn ($file) => $file instanceof TemporaryUploadedFile
                                                );

                                                if (
                                                    $hasNewUpload
                                                    && ! $get('documents_submitted')
                                                ) {
                                                    $fail(
                                                        'Please click "Submit Documents" before saving.'
                                                    );
                                                }
                                            };
                                        },
                                    ])

                                    ->dehydrated(true),

                                Placeholder::make('document_submit_action')
                                    ->key('document_submit_action')
                                    ->label('')
                                    ->content('')
                                    ->hintAction(
                                        FormAction::make('submit_documents')
                                            ->label(
                                                fn (Get $get, ?Model $record) => ($get('documents_submitted') || ($record && session()->has("customer_{$record->id}_docs_submitted")))
                                                    ? 'Documents Submitted'
                                                    : 'Submit Documents'
                                            )
                                            ->color(
                                                fn (Get $get, ?Model $record) => ($get('documents_submitted') || ($record && session()->has("customer_{$record->id}_docs_submitted")))
                                                    ? 'success'
                                                    : 'warning'
                                            )
                                            ->requiresConfirmation()
                                            ->action(function (?Model $record, Set $set, Get $get) {

                                                if (! $record) {
                                                    return;
                                                }

                                                $uploadedFiles = $get('disbursal_pdf');

                                                // dd($uploadedFiles);

                                                if (blank($uploadedFiles)) {
                                                    Notification::make()
                                                        ->title('Please upload the Disbursal PDF first.')
                                                        ->danger()
                                                        ->send();

                                                    return;
                                                }

                                                $alreadySubmitted = (bool) $record->documents_submitted;

                                                $filesArray = is_array($uploadedFiles) ? $uploadedFiles : [$uploadedFiles];

                                                $existingDocuments = CustomerDocument::where('customer_id', $record->id)
                                                    ->pluck('document_name')
                                                    ->toArray();

                                                // foreach ($filesArray as $singlePath) {

                                                //     if ($singlePath instanceof TemporaryUploadedFile) {

                                                //         $path = $singlePath->storePublicly(
                                                //             'disbursal-documents',
                                                //             'public'
                                                //         );
                                                //     } else {

                                                //         $path = $singlePath;
                                                //     }

                                                //     CustomerDocument::create([
                                                //         'customer_id' => $record->id,
                                                //         'document_type' => 'Disbursal Letter',
                                                //         'document_name' => basename($path),
                                                //         'document_path' => $path,
                                                //         'uploaded_by' => auth()->id(),
                                                //     ]);
                                                // }

                                                foreach ($filesArray as $singlePath) {

                                                    // Only create a CustomerDocument for a NEW upload.
                                                    if (! $singlePath instanceof TemporaryUploadedFile) {
                                                        continue;
                                                    }

                                                    $path = $singlePath->storePublicly(
                                                        'disbursal-documents',
                                                        'public'
                                                    );

                                                    CustomerDocument::create([
                                                        'customer_id' => $record->id,
                                                        'document_type' => 'Disbursal Document',
                                                        'document_name' => basename($path),
                                                        'document_path' => $path,
                                                        'uploaded_by' => auth()->id(),
                                                    ]);
                                                }

                                                $record = CustomerJourneyService::finalize($record);
                                                $set('documents_submitted', true);
                                                $set('disbursal_pdf', $filesArray);

                                                Notification::make()
                                                    ->title($alreadySubmitted ? 'Documents updated successfully.' : 'Documents submitted successfully.')
                                                    ->success()
                                                    ->send();

                                                // return redirect()->to(
                                                //     CustomerResource::getUrl('index')
                                                // );
                                            })
                                    ),
                            ])
                            ->columns(1)
                            ->live()

                            ->visible(
                                fn (Get $get) => in_array(
                                    strtolower((string) $get('journey_status')),
                                    [
                                        'sanctioned',
                                        // 'carry_forward',
                                        // 'dropped',
                                    ]
                                )
                            ),
                        // ---------------- GLOBAL REJECTION TERMINAL AREA ----------------
                        Section::make('Pipeline Exception / Rejection System')
                            ->icon(Heroicon::OutlinedXCircle)
                            ->schema([
                                Select::make('journey_not_approved_reason')
                                    ->label('Not Approved Stage Reason')
                                    ->options(fn (?Customer $record): array => CustomerStatusCatalog::current()->reasonOptions('journey_status', 'not_approved', $record?->journey_not_approved_reason))
                                    ->required(),

                                Textarea::make('not_approved_remarks')
                                    ->label('Detailed Terminal Rejection Remarks')
                                    ->rows(2)
                                    ->columnSpanFull()
                                    ->required(),
                            ])
                            ->columns(2)
                            ->visible(fn (Get $get): bool => strtolower((string) $get('journey_status')) === 'not_approved'),
                    ])
                    // ->columnSpan(1)
                    ->columnSpanFull()
                    ->hidden(fn () => auth()->user()->hasRole('Employee')),
            ]);
    }
}
