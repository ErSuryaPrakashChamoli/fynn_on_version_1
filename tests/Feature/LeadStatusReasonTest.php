<?php

namespace Tests\Feature;

use App\Filament\Resources\AssignedLeads\Pages\EditAssignedLead;
use App\Filament\Resources\Leads\Pages\CreateLead;
use App\Filament\Resources\Leads\Pages\EditLead;
use App\Filament\Resources\Leads\Pages\ListLeads;
use App\Filament\Resources\LeadStatuses\LeadStatusResource;
use App\Filament\Resources\LeadStatuses\Pages\CreateLeadStatus;
use App\Filament\Resources\LeadStatuses\Pages\EditLeadStatus;
use App\Filament\Resources\LeadStatuses\Pages\ListLeadStatuses;
use App\Http\Middleware\EnsureMonthlyTargetIsSet;
use App\Models\AiCustomerRecord;
use App\Models\AiDocumentSchema;
use App\Models\City;
use App\Models\CustomerAssignment;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\LeadStatus;
use App\Models\User;
use App\Services\CustomerAssignmentService;
use App\Services\FollowUpReminderService;
use App\Support\LeadListingPeriod;
use App\Support\LeadStatusCatalog;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The lead status dropdown and the "why" dropdown that depends on it: both
 * lists belong to the Admin (Leads → Lead Statuses), the pick is stored with
 * the lead and its follow-up log, and removing an option never touches what
 * was already logged.
 */
class LeadStatusReasonTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $caller;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Caller'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->withoutMiddleware(EnsureMonthlyTargetIsSet::class);

        City::forceCreate(['country' => 'India', 'state' => 'Karnataka', 'city' => 'Bangalore', 'is_active' => 1]);

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Admin');

        $employee = Employee::factory()->create(['designation' => Employee::DESIGNATION_CALLER, 'exit_status' => 'no']);
        $this->caller = User::factory()->create(['employee_id' => $employee->id]);
        $this->caller->assignRole('Caller');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function lead(array $attributes = []): Lead
    {
        return Lead::create([
            'employee_id' => $this->caller->employee_id,
            'customer_name' => 'Nisha Sharma',
            'mobile_no' => '8800618269',
            'job_location' => 'Bangalore',
            'follow_up_type' => 'Call',
            'status' => 'Pending',
            'remarks' => 'First call',
            'next_follow_up_date' => now()->addDays(2),
            ...$attributes,
        ]);
    }

    private function leadStatus(string $name): LeadStatus
    {
        return LeadStatus::query()->where('name', $name)->sole();
    }

    public function test_the_defaults_are_there_from_the_start(): void
    {
        $catalog = LeadStatusCatalog::current();

        $this->assertSame([
            'Pending', 'Call Back', 'Interested', 'Bureau Check', 'Eligible', 'Not Interested',
            'Busy', 'No Response', 'Not Eligible', 'Eligible for Other Bank', 'Dropped',
        ], array_keys($catalog->options()));
        $this->assertSame(['Not Interested', 'Not Eligible', 'Dropped'], $catalog->closed());
        $this->assertContains('Salary Criteria Met', $catalog->reasonOptions('Eligible'));
        $this->assertContains('Low Salary', $catalog->reasonOptions('Not Eligible'));
        $this->assertSame([], $catalog->reasonOptions('Busy'));
    }

    public function test_the_second_dropdown_follows_the_first(): void
    {
        $this->actingAs($this->caller);

        Livewire::test(CreateLead::class)
            ->assertFormFieldHidden('status_reason')
            ->fillForm(['status' => 'Eligible'])
            ->assertFormFieldVisible('status_reason')
            ->assertFormFieldExists('status_reason', fn ($field): bool => array_keys($field->getOptions()) === array_keys(LeadStatusCatalog::current()->reasonOptions('Eligible')))
            ->set('data.status_reason', 'Good CIBIL Score')
            ->set('data.status', 'Not Eligible')
            ->assertSet('data.status_reason', null)
            ->assertFormFieldExists('status_reason', fn ($field): bool => array_keys($field->getOptions()) === array_keys(LeadStatusCatalog::current()->reasonOptions('Not Eligible')))
            ->set('data.status', 'Busy')
            ->assertFormFieldHidden('status_reason');
    }

    public function test_reason_and_remarks_are_saved_on_the_lead_and_in_its_log(): void
    {
        $lead = $this->lead();
        $this->actingAs($this->caller);

        $page = Livewire::test(EditLead::class, ['record' => $lead->id])
            ->set('data.status', 'Not Eligible')
            ->fillForm(['remarks' => ''])
            ->call('save')
            ->assertHasFormErrors(['status_reason' => 'required', 'remarks' => 'required']);

        // A reason of another status is refused.
        $page->fillForm(['status_reason' => 'Good CIBIL Score', 'remarks' => 'Earns 12,000 a month'])
            ->call('save')
            ->assertHasFormErrors(['status_reason']);

        $page->fillForm(['status_reason' => 'Low Salary'])->call('save')->assertHasNoFormErrors();

        $lead->refresh();
        $this->assertSame(['Not Eligible', 'Low Salary', 'Earns 12,000 a month'], [$lead->status, $lead->status_reason, $lead->remarks]);
        $this->assertNull($lead->next_follow_up_date);

        $log = $lead->followUps()->latest('id')->first();
        $this->assertSame(['Not Eligible', 'Low Salary', 'Earns 12,000 a month'], [$log->status, $log->status_reason, $log->remarks]);

        Livewire::test(ListLeads::class)
            ->assertTableColumnStateSet('status_reason', 'Low Salary', $lead)
            ->assertTableColumnStateSet('remarks', 'Earns 12,000 a month', $lead);
    }

    public function test_moving_to_a_status_without_reasons_clears_the_old_reason(): void
    {
        $lead = $this->lead(['status' => 'Eligible', 'status_reason' => 'Company Listed']);
        $this->actingAs($this->caller);

        Livewire::test(EditLead::class, ['record' => $lead->id])
            ->assertFormSet(['status_reason' => 'Company Listed'])
            ->set('data.status', 'Busy')
            ->fillForm(['next_follow_up_date' => now()->addDay()->format('Y-m-d H:i')])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($lead->refresh()->status_reason);
    }

    public function test_an_assigned_lead_logs_the_reason_too(): void
    {
        $template = AiDocumentSchema::create(['name' => 'Axis', 'is_active' => true, 'fields' => []]);
        $record = AiCustomerRecord::create(['schema_id' => $template->id, 'status' => 'approved', 'data' => ['customer_name' => 'Sunil', 'mobile_number' => '9123456780']]);
        app(CustomerAssignmentService::class)->assign(collect([$record->id]), $this->caller->employee_id, CustomerAssignmentService::TARGET_AI_RECORD, null);
        $assignment = CustomerAssignment::query()->sole();
        $this->actingAs($this->caller);

        Livewire::test(EditAssignedLead::class, ['record' => $assignment->id])
            ->set('data.status', 'Eligible')
            ->fillForm(['follow_up_type' => 'Call', 'remarks' => 'All papers in', 'next_follow_up_date' => now()->addDay()->format('Y-m-d H:i')])
            ->call('save')
            ->assertHasFormErrors(['status_reason' => 'required'])
            ->fillForm(['status_reason' => 'Documents Complete'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('Documents Complete', $assignment->fresh()->latestFollowUp()->status_reason);

        Livewire::test(EditAssignedLead::class, ['record' => $assignment->id])
            ->assertFormSet(['status' => 'Eligible', 'status_reason' => 'Documents Complete']);
    }

    public function test_a_reminder_outcome_keeps_the_reason_only_with_its_status(): void
    {
        $lead = $this->lead(['status' => 'Eligible', 'status_reason' => 'Company Listed']);
        $service = app(FollowUpReminderService::class);

        $service->reschedule($lead->followUps()->latest('id')->first(), $this->admin, now()->addDays(4));
        $this->assertSame('Company Listed', $lead->refresh()->status_reason);

        $service->drop($lead->followUps()->latest('id')->first(), $this->admin, 'Switched off');
        $this->assertSame(['Dropped', null], [$lead->refresh()->status, $lead->status_reason]);
    }

    public function test_the_admin_adds_and_deletes_reasons_without_touching_old_leads(): void
    {
        $lead = $this->lead(['status' => 'Not Eligible', 'status_reason' => 'Low Salary', 'next_follow_up_date' => null]);
        $status = $this->leadStatus('Not Eligible');
        $this->actingAs($this->admin);

        $page = Livewire::test(EditLeadStatus::class, ['record' => $status->id]);
        $reasons = $page->get('data.reasons');
        $key = array_key_first(array_filter($reasons, fn (array $reason): bool => $reason['name'] === 'Low Salary'));
        unset($reasons[$key]);
        $page->set('data.reasons', [...$reasons, 'new' => ['name' => 'Age Limit', 'is_active' => true]])
            ->call('save')
            ->assertHasNoFormErrors();

        $options = LeadStatusCatalog::current()->reasonOptions('Not Eligible');
        $this->assertContains('Age Limit', $options);
        $this->assertNotContains('Low Salary', $options);

        // The lead keeps it, and can still be saved with it.
        Livewire::test(EditLead::class, ['record' => $lead->id])
            ->fillForm(['remarks' => 'Called again'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('Low Salary', $lead->refresh()->status_reason);
    }

    public function test_the_admin_adds_a_status_with_its_own_reasons_and_rules(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateLeadStatus::class)
            ->fillForm([
                'name' => 'Documents Awaited',
                'closes_follow_up' => true,
                'allows_conversion' => true,
                'reasons' => [['name' => 'Salary Slip Pending', 'is_active' => true]],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $catalog = LeadStatusCatalog::current();
        $this->assertContains('Documents Awaited', $catalog->options());
        $this->assertContains('Documents Awaited', LeadListingPeriod::statusOptions());
        $this->assertSame(['Salary Slip Pending' => 'Salary Slip Pending'], $catalog->reasonOptions('Documents Awaited'));

        $lead = $this->lead();
        Livewire::test(EditLead::class, ['record' => $lead->id])
            ->set('data.status', 'Documents Awaited')
            ->assertFormFieldHidden('next_follow_up_date')
            ->fillForm(['status_reason' => 'Salary Slip Pending', 'remarks' => 'Will send'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNull($lead->refresh()->next_follow_up_date);
        $this->assertTrue($lead->isConvertible());

        // In use now: it can be hidden but not deleted.
        $status = $this->leadStatus('Documents Awaited');
        $this->assertFalse(LeadStatusResource::canDelete($status));
        $status->update(['is_active' => false]);
        $this->assertNotContains('Documents Awaited', LeadStatusCatalog::current()->options());
        $this->assertContains('Documents Awaited', LeadStatusCatalog::current()->options('Documents Awaited'));
    }

    public function test_an_unused_added_status_can_be_deleted_and_a_built_in_one_cannot(): void
    {
        $added = LeadStatus::factory()->create(['name' => 'Wrong Number']);
        $added->reasons()->create(['name' => 'Not reachable']);
        $builtIn = $this->leadStatus('Busy');
        $this->actingAs($this->admin);

        Livewire::test(ListLeadStatuses::class)
            ->assertActionHidden(TestAction::make('delete')->table($builtIn))
            ->callAction(TestAction::make('delete')->table($added));

        $this->assertModelMissing($added);
        $this->assertDatabaseMissing('lead_status_reasons', ['name' => 'Not reachable']);

        Livewire::test(EditLeadStatus::class, ['record' => $builtIn->id])
            ->assertFormFieldDisabled('name')
            ->assertFormFieldDisabled('closes_follow_up')
            ->assertFormFieldDisabled('allows_conversion')
            ->fillForm(['is_active' => false])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNotContains('Busy', LeadStatusCatalog::current()->options());
    }

    public function test_a_status_without_active_reasons_asks_for_none(): void
    {
        $this->leadStatus('Eligible')->reasons()->update(['is_active' => false]);
        LeadStatusCatalog::forget();
        $this->actingAs($this->caller);

        Livewire::test(CreateLead::class)
            ->fillForm(['status' => 'Eligible'])
            ->assertFormFieldHidden('status_reason');
    }

    #[DataProvider('reservedNames')]
    public function test_names_the_listing_uses_are_refused(string $name): void
    {
        $this->actingAs($this->admin);

        Livewire::test(CreateLeadStatus::class)
            ->fillForm(['name' => $name])
            ->call('create')
            ->assertHasFormErrors(['name']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reservedNames(): array
    {
        return ['all' => ['all'], 'other' => ['other'], 'taken' => ['Eligible']];
    }

    public function test_only_the_admin_opens_the_screen(): void
    {
        $this->actingAs($this->caller);
        $this->assertFalse(LeadStatusResource::canAccess());
        $this->get(LeadStatusResource::getUrl('index'))->assertForbidden();

        $this->actingAs($this->admin);
        $this->assertTrue(LeadStatusResource::canAccess());
    }
}
