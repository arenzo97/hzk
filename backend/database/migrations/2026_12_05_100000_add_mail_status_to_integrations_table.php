<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->timestamp('mail_last_success_at')->nullable();
            $table->timestamp('mail_last_failure_at')->nullable();
            $table->text('mail_last_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('integrations', function (Blueprint $table) {
            $table->dropColumn(['mail_last_success_at', 'mail_last_failure_at', 'mail_last_error']);
        });
    }
};
