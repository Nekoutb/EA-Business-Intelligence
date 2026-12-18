<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Follow-up comments on a line of Clearance › Efficacité et délais. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clri_followups')) return;
        Schema::create('clri_followups', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tenant_id')->index();
            $t->string('row_key', 64);
            $t->unsignedBigInteger('file_id')->nullable();
            $t->string('file_name', 120)->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('user_name', 191)->nullable();
            $t->text('body');
            $t->timestamps();
            $t->index(['tenant_id', 'row_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clri_followups');
    }
};
