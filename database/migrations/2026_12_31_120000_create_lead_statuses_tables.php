<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lead status dropdown and its dependent "why" dropdown become lists the
 * Admin manages. The eleven statuses in use so far are kept as built-in
 * rows, and Eligible / Not Eligible start with a default set of reasons.
 */
return new class extends Migration
{
    /** name => [closes follow-up, allows conversion] */
    private const STATUSES = [
        'Pending' => [false, false],
        'Call Back' => [false, false],
        'Interested' => [false, true],
        'Bureau Check' => [false, false],
        'Eligible' => [false, true],
        'Not Interested' => [true, false],
        'Busy' => [false, false],
        'No Response' => [false, false],
        'Not Eligible' => [true, false],
        'Eligible for Other Bank' => [false, true],
        'Dropped' => [true, false],
    ];

    private const REASONS = [
        'Eligible' => [
            'Salary Criteria Met',
            'Good CIBIL Score',
            'Company Listed',
            'Documents Complete',
            'Other',
        ],
        'Not Eligible' => [
            'Company Not Listed',
            'CIBIL Score',
            'Defaulter / Bounces',
            'No Residence Proof',
            'Low Salary',
            'Location',
            'Other',
        ],
    ];

    public function up(): void
    {
        Schema::create('lead_statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 60)->unique();
            $table->boolean('is_system')->default(false);
            $table->boolean('closes_follow_up')->default(false);
            $table->boolean('allows_conversion')->default(false);
            $table->boolean('reason_required')->default(true);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('lead_status_reasons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lead_status_id')->constrained('lead_statuses')->cascadeOnDelete();
            $table->string('name', 120);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('leads', function (Blueprint $table): void {
            $table->string('status_reason', 120)->nullable()->after('status');
        });

        Schema::table('follow_ups', function (Blueprint $table): void {
            $table->string('status_reason', 120)->nullable()->after('status');
        });

        $now = now();
        $order = 0;

        foreach (self::STATUSES as $name => [$closesFollowUp, $allowsConversion]) {
            $statusId = DB::table('lead_statuses')->insertGetId([
                'name' => $name,
                'is_system' => true,
                'closes_follow_up' => $closesFollowUp,
                'allows_conversion' => $allowsConversion,
                'sort_order' => ++$order,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach (self::REASONS[$name] ?? [] as $index => $reason) {
                DB::table('lead_status_reasons')->insert([
                    'lead_status_id' => $statusId,
                    'name' => $reason,
                    'sort_order' => $index + 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('follow_ups', fn (Blueprint $table) => $table->dropColumn('status_reason'));
        Schema::table('leads', fn (Blueprint $table) => $table->dropColumn('status_reason'));
        Schema::dropIfExists('lead_status_reasons');
        Schema::dropIfExists('lead_statuses');
    }
};
