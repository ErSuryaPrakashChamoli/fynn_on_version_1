<?php

namespace Tests\Feature;

use App\Filament\Resources\LeadAssignmentReports\Tables\LeadAssignmentReportsTable;
use App\Support\LeadStatusCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LeadCallBackStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_call_back_is_an_open_follow_up_status(): void
    {
        $this->assertArrayHasKey('Call Back', LeadStatusCatalog::current()->options());
        $this->assertNotContains('Call Back', LeadStatusCatalog::current()->closed());
    }

    public function test_call_back_is_counted_in_the_lead_assignment_report(): void
    {
        $this->assertSame('call_back_count', LeadAssignmentReportsTable::REMARK_COUNTS['Call Back']);
    }
}
