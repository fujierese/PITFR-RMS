<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** DEC16-01: the Request Letter an outsider uploads with the reservation inquiry. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('facility_requests') && ! Schema::hasColumn('facility_requests', 'request_letter_file')) {
            Schema::table('facility_requests', function (Blueprint $table): void {
                $table->string('request_letter_file')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('facility_requests') && Schema::hasColumn('facility_requests', 'request_letter_file')) {
            Schema::table('facility_requests', function (Blueprint $table): void {
                $table->dropColumn('request_letter_file');
            });
        }
    }
};
