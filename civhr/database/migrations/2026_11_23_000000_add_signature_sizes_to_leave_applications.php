<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('leave_applications', 'signature_sizes')) {
            Schema::table('leave_applications', function (Blueprint $table) {
                // How big each block's signature prints, keyed by slot =>
                // scale (1 = the block's default size). Set by dragging the
                // corner handle on the printed form.
                $table->json('signature_sizes')->nullable()->after('signature_uploads');
            });
        }
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn('signature_sizes');
        });
    }
};
