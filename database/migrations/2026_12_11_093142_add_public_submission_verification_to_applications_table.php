<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->string('public_reference', 32)->nullable()->unique();
            $table->timestamp('public_email_verified_at')->nullable();
            $table->char('public_email_verification_token_hash', 64)->nullable();
            $table->timestamp('public_email_verification_expires_at')->nullable();
            $table->timestamp('public_privacy_consent_at')->nullable();
            $table->string('public_privacy_notice_version', 50)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('applications', function (Blueprint $table) {
            $table->dropColumn([
                'public_reference',
                'public_email_verified_at',
                'public_email_verification_token_hash',
                'public_email_verification_expires_at',
                'public_privacy_consent_at',
                'public_privacy_notice_version',
            ]);
        });
    }
};
