<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proof that the organizer said they have the right to use the photos they upload behind the sections of the invitation
 * (they may show minors who are not theirs): when and who. Kept in columns, not in `template_config`, which has a size
 * limit and is rewritten by templates. Additive and nullable: the old code keeps working with them in place.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->timestamp('photo_rights_accepted_at')->nullable();
            $table->unsignedBigInteger('photo_rights_accepted_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['photo_rights_accepted_at', 'photo_rights_accepted_by']);
        });
    }
};
