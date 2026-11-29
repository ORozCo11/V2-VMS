<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// recurrence_intervals.name held a month count; call it what it is.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recurrence_intervals', function (Blueprint $table) {
            $table->renameColumn('name', 'months');
        });
        Schema::table('recurrence_intervals', function (Blueprint $table) {
            $table->renameIndex('recurrence_intervals_name_unique', 'recurrence_intervals_months_unique');
        });
    }

    public function down(): void
    {
        Schema::table('recurrence_intervals', function (Blueprint $table) {
            $table->renameIndex('recurrence_intervals_months_unique', 'recurrence_intervals_name_unique');
        });
        Schema::table('recurrence_intervals', function (Blueprint $table) {
            $table->renameColumn('months', 'name');
        });
    }
};
