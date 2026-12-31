<?php

namespace Tests\Feature;

use App\Filament\Resources\AccountVerifications\AccountVerificationResource;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\CustomerSettlements\CustomerSettlementResource;
use App\Models\Customer;
use App\Models\CustomerSettlement;
use App\Models\User;
use App\Services\CustomerJourneyService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Since 2026-11-24 the customers listing shows the files ADDED in the
 * selected month, whatever their stage (an open journey no longer shows
 * under every month); with the "Disbursed" status picked it shows the files
 * DISBURSED in that month by disbursal_date, not created_at/approval_date
 * (App\Support\CustomerListingPeriod).
 * Customer Settlement and MIS Verification follow the same disbursal_date
 * rule rather than mis_disbursal_date/updated_at.
 */
class CustomerDisbursalDateFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'Admin']);
        Role::firstOrCreate(['name' => 'Accounts']);
        Role::firstOrCreate(['name' => 'MIS']);

        Carbon::setTestNow(Carbon::create(2026, 8, 27));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function actingAsAdmin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(['Admin', 'Accounts', 'MIS']);
        $this->actingAs($admin);

        return $admin;
    }

    public function test_sanction_sets_disbursal_date_only_when_disbursed(): void
    {
        $customer = Customer::factory()->create(['journey_status' => 'approved']);

        $disbursed = CustomerJourneyService::sanction($customer, [
            'disbursal_status' => 'disbursed',
            'disbursal_date' => '2026-08-15',
            'channel' => 'ruloans',
            'sanctioned_loan_amount' => '500000',
            'subvention' => '0',
            'cashback_option' => 'none',
            'sanctioned_remarks' => 'ok',
        ]);

        $this->assertSame('2026-08-15', $disbursed->disbursal_date->toDateString());

        $customer2 = Customer::factory()->create(['journey_status' => 'approved']);

        $carriedForward = CustomerJourneyService::sanction($customer2, [
            'disbursal_status' => 'carry_forward',
            'disbursal_reason' => 'Agreement Pending',
            'carry_forward_date' => '2026-09-01',
            'sanctioned_remarks' => 'ok',
        ]);

        $this->assertNull($carriedForward->disbursal_date);
    }

    public function test_customers_list_scopes_by_date_added_and_the_disbursed_status_by_disbursal_date(): void
    {
        $this->actingAsAdmin();

        $stillInPipeline = Customer::factory()->create([
            'journey_status' => 'sfl',
            'created_at' => Carbon::create(2026, 8, 3),
            'disbursal_status' => null,
            'disbursal_date' => null,
        ]);

        $openSinceJanuary = Customer::factory()->create([
            'journey_status' => 'sfl',
            'created_at' => Carbon::create(2026, 1, 5),
            'disbursal_status' => null,
            'disbursal_date' => null,
        ]);

        $disbursedInAugust = Customer::factory()->create([
            'journey_status' => 'sanctioned',
            'created_at' => Carbon::create(2026, 1, 5),
            'disbursal_status' => 'disbursed',
            'disbursal_date' => Carbon::create(2026, 8, 10),
        ]);

        $disbursedInJuly = Customer::factory()->create([
            'journey_status' => 'sanctioned',
            'created_at' => Carbon::create(2026, 8, 20),
            'disbursal_status' => 'disbursed',
            'disbursal_date' => Carbon::create(2026, 7, 1),
        ]);

        // All statuses: the files added in August, wherever they stand.
        Livewire::test(ListCustomers::class)
            ->assertCanSeeTableRecords([$stillInPipeline, $disbursedInJuly])
            ->assertCanNotSeeTableRecords([$disbursedInAugust, $openSinceJanuary])
            // Disbursed: the files disbursed in August, whenever added.
            ->set('customerStatus', 'sanctioned')
            ->assertCanSeeTableRecords([$disbursedInAugust])
            ->assertCanNotSeeTableRecords([$disbursedInJuly, $stillInPipeline, $openSinceJanuary]);
    }

    public function test_mis_verification_scopes_disbursed_customers_by_disbursal_date(): void
    {
        $this->actingAsAdmin();

        $disbursedInAugust = Customer::factory()->create([
            'disbursal_status' => 'disbursed',
            'disbursal_date' => Carbon::create(2026, 8, 10),
        ]);

        $disbursedInJuly = Customer::factory()->create([
            'disbursal_status' => 'disbursed',
            'disbursal_date' => Carbon::create(2026, 7, 10),
        ]);

        $ids = AccountVerificationResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($ids->contains($disbursedInAugust->id));
        $this->assertFalse($ids->contains($disbursedInJuly->id));
    }

    public function test_customer_settlement_scopes_by_the_customers_disbursal_date_not_mis_disbursal_date(): void
    {
        $this->actingAsAdmin();

        $customerDisbursedInAugust = Customer::factory()->create([
            'disbursal_status' => 'disbursed',
            'disbursal_date' => Carbon::create(2026, 8, 10),
        ]);

        $settlementInAugust = CustomerSettlement::create([
            'settlement_no' => 'STL-AUG',
            'customer_id' => $customerDisbursedInAugust->id,
            'version' => 1,
            // Bank's own reported date is deliberately in a different
            // month, to prove the filter no longer keys off this column.
            'mis_disbursal_date' => Carbon::create(2026, 7, 1),
        ]);

        $customerDisbursedInJuly = Customer::factory()->create([
            'disbursal_status' => 'disbursed',
            'disbursal_date' => Carbon::create(2026, 7, 10),
        ]);

        $settlementInJuly = CustomerSettlement::create([
            'settlement_no' => 'STL-JUL',
            'customer_id' => $customerDisbursedInJuly->id,
            'version' => 1,
            'mis_disbursal_date' => Carbon::create(2026, 8, 1),
        ]);

        $ids = CustomerSettlementResource::getEloquentQuery()->pluck('id');

        $this->assertTrue($ids->contains($settlementInAugust->id));
        $this->assertFalse($ids->contains($settlementInJuly->id));
    }
}
