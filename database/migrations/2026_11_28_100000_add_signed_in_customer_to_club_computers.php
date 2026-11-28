<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The customer signed in on the PC (from the agent heartbeat) and since when they have had no
     * paid session: the server signs them out after the club's time, the map shows them.
     */
    public function up(): void
    {
        Schema::table('club_computers', function (Blueprint $table) {
            $table->foreignId('signed_in_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('unpaid_since')->nullable();
            $table->boolean('unpaid_after_session')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('club_computers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('signed_in_user_id');
            $table->dropColumn(['unpaid_since', 'unpaid_after_session']);
        });
    }
};
