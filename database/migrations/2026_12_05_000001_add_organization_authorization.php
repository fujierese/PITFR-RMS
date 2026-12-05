<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * FIX-02-DEC: Organization Authorization, separate from Account Verification.
 * - users.org_affiliation_status: not_applicable | pending | authorized | not_authorized
 *   (expired is computed from the membership's valid-until date).
 * - users.org_affiliation_position: the position in the organization being requested.
 * - users.org_authority: the institutionally designated authority that decides organization
 *   authorizations (set by the System Administrator).
 * - student_organization_members: validity and revocation of a representative authorization.
 * Existing memberships keep their current request rights (no record is changed in meaning).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'org_affiliation_position')) {
                $table->string('org_affiliation_position', 100)->nullable();
            }
            if (! Schema::hasColumn('users', 'org_authority')) {
                $table->boolean('org_authority')->default(false);
            }
        });

        Schema::table('student_organization_members', function (Blueprint $table): void {
            if (! Schema::hasColumn('student_organization_members', 'authorized_until')) {
                $table->date('authorized_until')->nullable();
                $table->unsignedBigInteger('authorized_by_id')->nullable();
                $table->timestamp('authorized_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->unsignedBigInteger('revoked_by_id')->nullable();
                $table->string('revocation_reason', 500)->nullable();
            }
        });

        // FIX-07 wording -> the authorization statuses.
        if (Schema::hasColumn('users', 'org_affiliation_status')) {
            DB::table('users')->where('org_affiliation_status', 'verified')->update(['org_affiliation_status' => 'authorized']);
            DB::table('users')->where('org_affiliation_status', 'rejected')->update(['org_affiliation_status' => 'not_authorized']);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'org_affiliation_status')) {
            DB::table('users')->where('org_affiliation_status', 'authorized')->update(['org_affiliation_status' => 'verified']);
            DB::table('users')->where('org_affiliation_status', 'not_authorized')->update(['org_affiliation_status' => 'rejected']);
            DB::table('users')->where('org_affiliation_status', 'not_applicable')->update(['org_affiliation_status' => null]);
        }
        Schema::table('student_organization_members', function (Blueprint $table): void {
            foreach (['revocation_reason', 'revoked_by_id', 'revoked_at', 'authorized_at', 'authorized_by_id', 'authorized_until'] as $column) {
                if (Schema::hasColumn('student_organization_members', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
        Schema::table('users', function (Blueprint $table): void {
            foreach (['org_authority', 'org_affiliation_position'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
