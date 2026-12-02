<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('applicants', function (Blueprint $table) {
            $table->string('gender', 30)->nullable()->after('date_of_birth');
            $table->string('email')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('applicants')->whereNull('email')->exists()) {
            throw new RuntimeException('Applicant emails cannot be made required while null email records exist.');
        }

        Schema::table('applicants', function (Blueprint $table) {
            $table->dropColumn('gender');
            $table->string('email')->nullable(false)->change();
        });
    }
};
