<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('v_ring_groups', 'ring_group_fail_on_single_reject')) {
            Schema::table('v_ring_groups', function (Blueprint $table) {
                $table->string('ring_group_fail_on_single_reject', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v_ring_groups', 'ring_group_fail_on_single_reject')) {
            Schema::table('v_ring_groups', function (Blueprint $table) {
                $table->dropColumn('ring_group_fail_on_single_reject');
            });
        }
    }
};
