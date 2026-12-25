<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Task 208 — a private message in the internal thread: the token of whoever it is sent to, in the
 * mention token format (`user:{id}` or `role:accountant` / `role:branch-admin`). NULL = everyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_messages', function (Blueprint $table) {
            $table->string('private_to', 40)->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_messages', function (Blueprint $table) {
            $table->dropColumn('private_to');
        });
    }
};
