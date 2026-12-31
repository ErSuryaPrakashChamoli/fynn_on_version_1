<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every status dropdown of the customer journey gets a dependent "why"
 * dropdown whose options the Admin manages. The statuses themselves stay
 * fixed: they move the file and feed targets and incentives. The Not Eligible
 * and Not Approved reasons already in use keep their stored codes.
 */
return new class extends Migration
{
    /** [field, value, label, reason mandatory, [stored value => label] or [label]] */
    private const STATUSES = [
        ['eligibility_status', 'eligible', 'Eligible', true, [
            'Salary Criteria Met', 'Good CIBIL Score', 'Company Listed', 'Documents Complete', 'Other',
        ]],
        ['eligibility_status', 'not_eligible', 'Not Eligible', true, [
            'company_not_listed' => 'Company Not Listed',
            'cibil_score' => 'CIBIL Score',
            'defaulter_bounces' => 'Defaulter / Bounces',
            'no_residence_proof' => 'No Residence Proof',
            'low_salary' => 'Low Salary',
            'location_issue' => 'Location',
            'Other',
        ]],
        ['eligibility_status', 'consent_pending', 'Consent Pending', true, [
            'Customer Will Confirm Later', 'OTP Not Shared', 'Customer Not Reachable', 'Other',
        ]],
        ['documentation_status', 'pending', 'Pending', true, [
            'Customer Yet to Share', 'Incomplete Documents', 'Unclear or Wrong Documents', 'Password Protected File', 'Other',
        ]],
        ['documentation_status', 'complete', 'Complete', false, [
            'All Documents Received', 'Received with Exception', 'Other',
        ]],
        ['underwriting_status', 'in_process', 'In Process', false, [
            'Under Credit Review', 'Bank Query Raised', 'Verification Pending', 'Other',
        ]],
        ['underwriting_status', 'approved', 'Approved', false, [
            'Approved as Applied', 'Approved with Lower Amount', 'Approved with Conditions', 'Other',
        ]],
        ['underwriting_status', 'rejected', 'Rejected', true, [
            'Low CIBIL Score', 'Defaulter / Bounces', 'Low Salary', 'High Existing Obligations', 'Verification Negative', 'Location Not Serviceable', 'Other',
        ]],
        ['disbursal_status', 'disbursed', 'Disbursed', false, [
            'Full Amount Disbursed', 'Part Amount Disbursed', 'Other',
        ]],
        ['disbursal_status', 'carry_forward', 'Carry Forward', true, [
            'Customer Asked for Later Date', 'Bank Processing Delay', 'Agreement Pending', 'Other',
        ]],
        ['disbursal_status', 'dropped', 'Dropped', true, [
            'Took Loan Elsewhere', 'Rate or Charges Not Acceptable', 'Loan No Longer Needed', 'Customer Not Responding', 'Other',
        ]],
        ['disbursal_status', 'on_hold', 'On Hold', true, [
            'Customer Request', 'Document Query', 'Bank Hold', 'Other',
        ]],
        ['journey_status', 'not_approved', 'Not Approved', true, [
            'cibil_score' => 'CIBIL Score Issue',
            'defaulter_bounces' => 'Defaulter / Technical Bounces',
            'no_residence_proof' => 'No Residence Proof Found',
            'low_salary' => 'Low Salary Cap',
            'location_issue' => 'Location Blacklisted',
        ]],
    ];

    public function up(): void
    {
        Schema::create('customer_statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('field', 40);
            $table->string('value', 40);
            $table->string('name', 60);
            $table->boolean('reason_required')->default(false);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['field', 'value']);
        });

        Schema::create('customer_status_reasons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('customer_status_id')->constrained('customer_statuses')->cascadeOnDelete();
            $table->string('value', 120);
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['customer_status_id', 'value']);
        });

        Schema::table('customers', function (Blueprint $table): void {
            $table->string('documentation_reason', 120)->nullable()->after('documentation_status');
            $table->string('underwriting_reason', 120)->nullable()->after('underwriting_status');
            $table->string('disbursal_reason', 120)->nullable()->after('disbursal_status');
        });

        Schema::table('customer_eligibility_logs', function (Blueprint $table): void {
            $table->string('reason')->nullable()->after('to_status');
        });

        $now = now();

        foreach (self::STATUSES as $order => [$field, $value, $name, $required, $reasons]) {
            $statusId = DB::table('customer_statuses')->insertGetId([
                'field' => $field,
                'value' => $value,
                'name' => $name,
                'reason_required' => $required,
                'sort_order' => $order + 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $position = 0;

            foreach ($reasons as $code => $label) {
                DB::table('customer_status_reasons')->insert([
                    'customer_status_id' => $statusId,
                    'value' => is_string($code) ? $code : $label,
                    'name' => $label,
                    'sort_order' => ++$position,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('customer_eligibility_logs', fn (Blueprint $table) => $table->dropColumn('reason'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn(['documentation_reason', 'underwriting_reason', 'disbursal_reason']));
        Schema::dropIfExists('customer_status_reasons');
        Schema::dropIfExists('customer_statuses');
    }
};
