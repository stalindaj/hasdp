<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('leave_applications', 'signatures_hidden')) {
            Schema::table('leave_applications', function (Blueprint $table) {
                // Blocks whose signature was removed from this one form (a
                // list of slots). Hides the account e-signature there too,
                // until a signature is uploaded onto that block again.
                $table->json('signatures_hidden')->nullable()->after('signature_sizes');
            });
        }
    }

    public function down(): void
    {
        Schema::table('leave_applications', function (Blueprint $table) {
            $table->dropColumn('signatures_hidden');
        });
    }
};
