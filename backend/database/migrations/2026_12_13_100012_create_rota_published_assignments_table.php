<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rota_published_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rota_id')->constrained('rotas')->cascadeOnDelete();
            $table->foreignId('person_id')->nullable()->constrained('people')->nullOnDelete();
            $table->string('person_name')->comment('name at publish time, kept when the person is deleted');
            $table->foreignId('rota_date_id')->nullable()->constrained('rota_dates')->nullOnDelete();
            $table->foreignId('rota_role_id')->nullable()->constrained('rota_roles')->nullOnDelete();
            $table->foreignId('calendar_entry_id')->nullable()->constrained('calendar_entries')->nullOnDelete();
            $table->date('date')->comment('entry date at publish time');
            $table->string('label')->nullable()->comment('entry title at publish time');
            $table->string('role_name')->nullable();
            $table->unsignedInteger('role_sort')->nullable();
            $table->string('note', 80)->nullable();
            $table->timestamps();

            $table->index(['rota_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rota_published_assignments');
    }
};
