<?php

namespace Tests\Feature;

use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\CustomerStatuses\CustomerStatusResource;
use App\Filament\Resources\CustomerStatuses\Pages\EditCustomerStatus;
use App\Filament\Resources\CustomerStatuses\Pages\ListCustomerStatuses;
use App\Http\Middleware\EnsureMonthlyTargetIsSet;
use App\Models\City;
use App\Models\Customer;
use App\Models\CustomerStatus;
use App\Models\CustomerStatusReason;
use App\Models\Employee;
use App\Models\User;
use App\Services\CustomerEligibilityService;
use App\Services\CustomerJourneyService;
use App\Support\CustomerEditableFields;
use App\Support\CustomerStatusCatalog;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Every customer journey status has a dependent "Why ...?" dropdown whose
 * options the Admin manages in Customers → Customer Statuses.
 */
class CustomerStatusReasonTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Business Head', 'Cluster Manager', 'Manager', 'Team Leader', 'Caller'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutMiddleware(EnsureMonthlyTargetIsSet::class);

        City::forceCreate(['country' => 'India', 'state' => 'Karnataka', 'city' => 'Bangalore', 'is_active' => 1]);

        $this->admin = $this->userWithRole('Admin', Employee::DESIGNATION_ADMIN);
        $this->actingAs($this->admin);
    }

    public function test_every_status_starts_with_reasons_and_old_codes_keep_their_labels(): void
    {
        $catalog = CustomerStatusCatalog::current();

        foreach (CustomerStatus::query()->get() as $status) {
            $this->assertNotEmpty($catalog->reasonOptions($status->field, $status->value), "{$status->field} {$status->value}");
        }

        $this->assertSame('CIBIL Score', $catalog->reasonLabel('eligibility_status', 'not_eligible', 'cibil_score'));
        $this->assertSame('CIBIL Score Issue', $catalog->reasonLabel('journey_status', 'not_approved', 'cibil_score'));
        $this->assertSame('internal bounces', $catalog->reasonLabel('eligibility_status', 'not_eligible', 'internal bounces'));
    }

    public function test_the_create_form_offers_the_reasons_of_the_chosen_eligibility(): void
    {
        $page = Livewire::test(CreateCustomer::class)
            ->fillForm(['eligibility_status' => 'eligible'])
            ->assertFormFieldVisible('eligibility_remarks')
            ->assertFormFieldExists('eligibility_reason', fn ($field): bool => array_key_exists('Salary Criteria Met', $field->getOptions())
                && ! array_key_exists('low_salary', $field->getOptions()))
            ->fillForm(['eligibility_reason' => 'Salary Criteria Met']);

        $page->fillForm(['eligibility_status' => 'not_eligible'])
            ->assertFormSet(['eligibility_reason' => null])
            ->assertFormFieldExists('eligibility_reason', fn ($field): bool => array_key_exists('low_salary', $field->getOptions()))
            ->call('create')
            ->assertHasFormErrors(['eligibility_reason' => 'required']);
    }

    public function test_an_approved_duplicate_pan_request_can_still_choose_its_reason(): void
    {
        $page = Livewire::test(CreateCustomer::class)
            ->fillForm(['eligibility_status' => 'eligible'])
            ->set('data.existing_customer_id', $this->customer([])->id)
            ->assertFormFieldDisabled('eligibility_reason');

        $page->set('isApprovedPanRequest', true)
            ->assertFormFieldEnabled('eligibility_reason')
            ->assertFormFieldEnabled('eligibility_remarks');
    }

    public function test_the_reason_and_remarks_are_kept_in_the_eligibility_log(): void
    {
        $customer = $this->customer(['eligibility_status' => 'consent_pending', 'journey_status' => 'not_started']);

        Livewire::test(ViewCustomer::class, ['record' => $customer->id])
            ->callAction(TestAction::make('changeEligibility')->schemaComponent('customerEligibility'), ['eligibility_status' => 'eligible'])
            ->assertHasActionErrors(['eligibility_reason' => 'required']);

        Livewire::test(ViewCustomer::class, ['record' => $customer->id])
            ->callAction(TestAction::make('changeEligibility')->schemaComponent('customerEligibility'), [
                'eligibility_status' => 'eligible',
                'eligibility_reason' => 'Company Listed',
                'remarks' => 'Checked with HR.',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('Company Listed', $customer->fresh()->eligibility_reason);
        $this->assertDatabaseHas('customer_eligibility_logs', [
            'customer_id' => $customer->id,
            'reason' => 'Company Listed',
            'remarks' => 'Checked with HR.',
        ]);

        Livewire::test(ViewCustomer::class, ['record' => $customer->id])->assertSee('Company Listed');
    }

    public function test_the_service_refuses_a_missing_or_foreign_eligibility_reason(): void
    {
        $service = app(CustomerEligibilityService::class);

        foreach ([null, 'low_salary'] as $reason) {
            $customer = $this->customer(['eligibility_status' => 'consent_pending', 'journey_status' => 'not_started']);

            try {
                $service->changeStatus($this->admin, $customer, 'eligible', $reason);
                $this->fail('The reason must be one of the Eligible reasons.');
            } catch (AuthorizationException) {
                $this->assertSame('consent_pending', $customer->fresh()->eligibility_status);
            }
        }
    }

    public function test_documentation_asks_why_it_is_pending_and_saves_it(): void
    {
        $customer = $this->customer(['journey_status' => 'sfl', 'documentation_status' => 'complete', 'sfl_remarks' => 'Login done.']);

        Livewire::test(EditCustomer::class, ['record' => $customer->id])
            ->fillForm(['documentation_status' => 'pending', 'pending_document' => ['payslip']])
            ->assertFormFieldVisible('documentation_reason')
            ->call('save')
            ->assertHasFormErrors(['documentation_reason' => 'required'])
            ->fillForm(['documentation_reason' => 'Incomplete Documents'])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer->refresh();
        $this->assertSame('pending', $customer->documentation_status);
        $this->assertSame('Incomplete Documents', $customer->documentation_reason);
    }

    public function test_underwriting_rejected_asks_why_and_saves_it(): void
    {
        $customer = $this->customer(['journey_status' => 'underwriting', 'underwriting_status' => 'in_process', 'underwriting_remarks' => 'With credit.']);

        Livewire::test(EditCustomer::class, ['record' => $customer->id])
            ->fillForm(['underwriting_status' => 'rejected'])
            ->call('save')
            ->assertHasFormErrors(['underwriting_reason' => 'required'])
            ->fillForm(['underwriting_reason' => 'Verification Negative'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Verification Negative', $customer->fresh()->underwriting_reason);
    }

    public function test_disbursal_on_hold_asks_why_and_the_service_checks_it_too(): void
    {
        $customer = $this->approvedCustomer();

        Livewire::test(EditCustomer::class, ['record' => $customer->id])
            ->fillForm(['disbursal_status' => 'on_hold', 'sanctioned_remarks' => 'Waiting.'])
            ->call('save')
            ->assertHasFormErrors(['disbursal_reason' => 'required'])
            ->fillForm(['disbursal_reason' => 'Bank Hold'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Bank Hold', $customer->fresh()->disbursal_reason);

        try {
            CustomerJourneyService::sanction($customer->fresh(), ['disbursal_status' => 'dropped', 'sanctioned_remarks' => 'Gone.']);
            $this->fail('A dropped file needs its reason.');
        } catch (ValidationException $exception) {
            $this->assertSame(['disbursal_reason'], array_keys($exception->errors()));
        }
    }

    public function test_a_file_past_its_step_saves_without_the_reason_it_never_had(): void
    {
        $customer = $this->approvedCustomer(['documentation_status' => 'pending', 'pending_document' => ['payslip'], 'disbursal_status' => 'dropped', 'journey_status' => 'dropped', 'sanctioned_remarks' => 'Gone.']);

        Livewire::test(EditCustomer::class, ['record' => $customer->id])
            ->call('save')
            ->assertHasNoFormErrors(['documentation_reason', 'underwriting_reason', 'disbursal_reason']);
    }

    public function test_a_status_changed_elsewhere_drops_the_old_reason(): void
    {
        $customer = $this->approvedCustomer(['disbursal_status' => 'on_hold', 'disbursal_reason' => 'Bank Hold']);

        $customer->update(['disbursal_status' => 'dropped']);
        $this->assertNull($customer->fresh()->disbursal_reason);

        $customer->update(['disbursal_status' => 'on_hold', 'disbursal_reason' => 'Document Query']);
        $this->assertSame('Document Query', $customer->fresh()->disbursal_reason);
    }

    public function test_the_admin_adds_renames_and_deletes_reasons(): void
    {
        $status = CustomerStatus::query()->where(['field' => 'disbursal_status', 'value' => 'dropped'])->sole();
        $customer = $this->approvedCustomer(['disbursal_status' => 'dropped', 'disbursal_reason' => 'Took Loan Elsewhere']);

        $page = Livewire::test(EditCustomerStatus::class, ['record' => $status->id]);
        $items = collect($page->instance()->data['reasons']);
        $removed = $items->search(fn (array $item): bool => $item['name'] === 'Took Loan Elsewhere');
        $renamed = $items->search(fn (array $item): bool => $item['name'] === 'Other');

        $reasons = $items->forget($removed)->all();
        $reasons[$renamed]['name'] = 'Something Else';
        $reasons['new'] = ['name' => 'Family Objection', 'is_active' => true];

        $page->set('data.reasons', $reasons)->call('save')->assertHasNoFormErrors();

        $catalog = CustomerStatusCatalog::current();
        $options = $catalog->reasonOptions('disbursal_status', 'dropped');

        $this->assertSame('Family Objection', $options['Family Objection']);
        $this->assertSame('Something Else', $options['Other']);
        $this->assertArrayNotHasKey('Took Loan Elsewhere', $options);

        // The file that carries the deleted reason still shows and offers it.
        $this->assertSame('Took Loan Elsewhere', $customer->fresh()->disbursal_reason);
        $this->assertArrayHasKey('Took Loan Elsewhere', $catalog->reasonOptions('disbursal_status', 'dropped', 'Took Loan Elsewhere'));
        $this->assertArrayHasKey('Family Objection', CustomerEditableFields::choices('disbursal_reason'));
    }

    public function test_a_new_reason_never_takes_the_value_of_a_renamed_one(): void
    {
        $status = CustomerStatus::query()->where(['field' => 'disbursal_status', 'value' => 'on_hold'])->sole();
        $status->reasons()->where('name', 'Other')->sole()->update(['name' => 'Something Else']);

        /** @var CustomerStatusReason $reason */
        $reason = $status->reasons()->create(['name' => 'Other']);

        $this->assertSame('Other (2)', $reason->value);
    }

    public function test_reasons_can_be_made_optional(): void
    {
        CustomerStatus::query()->where(['field' => 'disbursal_status', 'value' => 'on_hold'])->sole()->update(['reason_required' => false]);

        $customer = CustomerJourneyService::sanction($this->approvedCustomer(), ['disbursal_status' => 'on_hold', 'sanctioned_remarks' => 'Waiting.']);

        $this->assertSame('on_hold', $customer->disbursal_status);
        $this->assertNull($customer->disbursal_reason);
    }

    public function test_only_the_admin_manages_the_reasons_and_statuses_stay_fixed(): void
    {
        $status = CustomerStatus::query()->first();

        Livewire::test(ListCustomerStatuses::class)
            ->assertCanSeeTableRecords([$status])
            ->assertActionDoesNotExist('create');

        $this->assertFalse(CustomerStatusResource::canCreate());
        $this->assertFalse(CustomerStatusResource::getDeleteAuthorizationResponse($status)->allowed());

        $this->actingAs($this->userWithRole('Caller', Employee::DESIGNATION_CALLER));
        $this->assertFalse(CustomerStatusResource::canAccess());
        $this->get(CustomerStatusResource::getUrl('index'))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function approvedCustomer(array $attributes = []): Customer
    {
        return $this->customer([
            'journey_status' => 'approved',
            'underwriting_status' => 'approved',
            'approval_date' => today()->subDay()->toDateString(),
            'underwriting_remarks' => 'Case approved.',
            'approved_loan_amount' => 911441,
            'sanctioned_bank' => 'HDFC Bank',
            'approved_remarks' => 'Approved.',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(array $attributes): Customer
    {
        return Customer::factory()->create([
            'assign_to' => $this->admin->employee_id,
            'employee_id' => $this->admin->employee_id,
            'eligibility_status' => 'eligible',
            'eligibility_reason' => null,
            'pan_number' => fake()->unique()->regexify('[A-Z]{5}[0-9]{4}[A-Z]'),
            'job_location' => 'Bangalore',
            'residence_location' => 'Bangalore',
            'current_location' => 'Bangalore',
            'loan_applied' => 'personal_loan',
            'bank_eligible_for' => 'HDFC Bank',
            'eligible_loan_amount' => 911441,
            'lan_no' => 'LAN1',
            'documentation_status' => 'complete',
            'sfl_remarks' => 'Complete.',
            'journey_not_approved_reason' => null,
            'disbursal_finalized' => false,
            ...$attributes,
        ]);
    }

    private function userWithRole(string $role, int $designation): User
    {
        $employee = Employee::factory()->create(['designation' => $designation, 'exit_status' => 'no']);
        $user = User::factory()->create(['employee_id' => $employee->id]);
        $user->assignRole($role);

        return $user;
    }
}
