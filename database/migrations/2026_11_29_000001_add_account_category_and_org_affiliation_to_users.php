<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FIX-07: category-specific account details collected at sign-up and in Edit User
 * Account, and a student organization affiliation check kept separate from identity
 * verification (a COR proves enrolment, not an officer position).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'staff_id')) {
                $table->string('staff_id', 50)->nullable();
            }
            if (! Schema::hasColumn('users', 'claimed_student_organization_id')) {
                $table->unsignedBigInteger('claimed_student_organization_id')->nullable();
            }
            if (! Schema::hasColumn('users', 'claimed_faculty_adviser')) {
                $table->boolean('claimed_faculty_adviser')->default(false);
            }
            if (! Schema::hasColumn('users', 'org_affiliation_status')) {
                $table->string('org_affiliation_status', 20)->nullable(); // pending | verified | rejected
                $table->string('org_affiliation_document_type', 50)->nullable();
                $table->string('org_affiliation_file')->nullable();
                $table->string('org_affiliation_academic_year', 20)->nullable();
                $table->string('org_affiliation_note', 500)->nullable();
                $table->unsignedBigInteger('org_affiliation_reviewed_by_id')->nullable();
                $table->timestamp('org_affiliation_reviewed_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            foreach (['org_affiliation_reviewed_at', 'org_affiliation_reviewed_by_id', 'org_affiliation_note', 'org_affiliation_academic_year',
                'org_affiliation_file', 'org_affiliation_document_type', 'org_affiliation_status', 'claimed_faculty_adviser',
                'claimed_student_organization_id', 'staff_id'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
