<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Mandatory/Forced Leave gets its own 5 days a year (like Wellness and SPL)
 * instead of drawing from VL. Existing approved mandatory leaves had already
 * been deducted from VL; those ledger rows are removed so the VL comes back,
 * and the days now count against the new mandatory balance instead.
 */
return new class extends Migration
{
    public function up(): void
    {
        $typeIds = DB::table('leave_types')->where('code', 'forced')->pluck('id');
        if ($typeIds->isEmpty()) {
            return;
        }

        DB::table('leave_types')->whereIn('id', $typeIds)->update(['credit_kind' => 'fl']);

        $leaveIds = DB::table('leave_applications')->whereIn('leave_type_id', $typeIds)->pluck('id');
        DB::table('leave_credit_entries')
            ->whereIn('leave_application_id', $leaveIds)
            ->where('kind', 'vl')
            ->delete();
    }

    public function down(): void
    {
        // Back to drawing from VL; re-deciding a leave re-posts its deduction.
        DB::table('leave_types')->where('code', 'forced')->update(['credit_kind' => 'vl']);
    }
};
