<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conversation state that lives longer than one run: one row per thread. It must be on the same connection as
 * agenticgraph_executions, because a run saves its thread in the transaction that ends the run.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('agenticgraph_threads')) {
            return;
        }

        Schema::create('agenticgraph_threads', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('schema');
            $table->unsignedSmallInteger('schema_version');
            $table->unsignedBigInteger('version');
            $table->json('state');
            $table->unsignedInteger('bytes');
            $table->string('last_execution_id')->nullable();
            $table->timestamps();

            $table->index('updated_at'); // agenticgraph:threads:prune
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agenticgraph_threads');
    }
};
