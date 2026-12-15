<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * DEC15-005: secure document resubmission for unverified accounts.
 *  - users: the hash and expiry of the one active single-use resubmission link.
 *  - account_verification_documents: earlier uploads kept as "superseded" for audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'verification_status')) {
            Schema::table('users', function (Blueprint $table): void {
                if (! Schema::hasColumn('users', 'verification_resubmit_token')) {
                    $table->string('verification_resubmit_token', 64)->nullable()->unique();
                }
                if (! Schema::hasColumn('users', 'verification_resubmit_expires_at')) {
                    $table->timestamp('verification_resubmit_expires_at')->nullable();
                }
            });
        }

        if (! Schema::hasTable('account_verification_documents')) {
            Schema::create('account_verification_documents', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('kind', 20); // identity | affiliation
                $table->string('document_type', 50)->nullable();
                $table->string('file_path');
                $table->string('document_period')->nullable();
                $table->string('status', 20)->default('superseded');
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('superseded_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_verification_documents');
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                foreach (['verification_resubmit_token', 'verification_resubmit_expires_at'] as $column) {
                    if (Schema::hasColumn('users', $column)) {
                        if ($column === 'verification_resubmit_token') {
                            $table->dropUnique(['verification_resubmit_token']);
                        }
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
