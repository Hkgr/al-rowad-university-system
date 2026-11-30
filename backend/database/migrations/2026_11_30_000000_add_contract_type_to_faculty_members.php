<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contract type of a teacher (full_time / part_time / hourly), entered by the
 * administrative VP and shown to the dean. Nullable: existing teachers stay
 * unclassified until someone records it; nothing is inferred or backfilled.
 * The same change is available as manual SQL in
 * database/sql/faculty-contract-type/01_apply.sql.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('faculty_members') || Schema::hasColumn('faculty_members', 'contract_type')) {
            return;
        }

        Schema::table('faculty_members', function (Blueprint $table): void {
            $table->string('contract_type', 20)->nullable()->after('academic_rank');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('faculty_members') && Schema::hasColumn('faculty_members', 'contract_type')) {
            Schema::table('faculty_members', function (Blueprint $table): void {
                $table->dropColumn('contract_type');
            });
        }
    }
};
