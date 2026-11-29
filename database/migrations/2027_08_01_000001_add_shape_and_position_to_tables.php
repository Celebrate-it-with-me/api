<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seating 1.5: the shape of a table (`round` | `rectangular` | `imperial`, validated by the FormRequest, not by a
 * CHECK, so a new shape never needs a constraint rebuilt) and a reserved free-plan `position` ({x, y}) that the 1.5
 * screens do not use yet. Both are additive: on PostgreSQL a constant default only touches metadata, so the table is
 * not rewritten and the old code keeps working with the new columns in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tables', function (Blueprint $table) {
            $table->string('shape', 12)->default('round')->after('type');
            $table->jsonb('position')->nullable()->after('shape');
        });
    }

    public function down(): void
    {
        Schema::table('tables', function (Blueprint $table) {
            $table->dropColumn(['shape', 'position']);
        });
    }
};
