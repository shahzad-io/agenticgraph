<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('agenticgraph_executions', 'end_pending_at')) {
            return;
        }

        Schema::table('agenticgraph_executions', function (Blueprint $table) {
            $table->timestamp('end_pending_at')->nullable()->index(); // NULL: nothing is pending
            $table->string('end_claim', 32)->nullable();
            $table->json('end_pending')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('agenticgraph_executions', 'end_pending_at')) {
            return;
        }

        // The index first: SQLite cannot drop an indexed column.
        Schema::table('agenticgraph_executions', function (Blueprint $table) {
            $table->dropIndex(['end_pending_at']);
        });
        Schema::table('agenticgraph_executions', function (Blueprint $table) {
            $table->dropColumn(['end_pending_at', 'end_claim', 'end_pending']);
        });
    }
};
