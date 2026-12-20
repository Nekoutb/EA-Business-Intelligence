<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Daily count and amount of each queue of Clearance › Efficacité et délais, for the trend on each tile. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clri_queue_history')) return;
        Schema::create('clri_queue_history', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id');
            $t->date('day');
            $t->string('queue', 32);
            $t->unsignedInteger('count')->default(0);
            $t->decimal('amount', 18, 2)->default(0);
            $t->timestamp('updated_at')->nullable();
            $t->unique(['tenant_id', 'day', 'queue']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clri_queue_history');
    }
};
