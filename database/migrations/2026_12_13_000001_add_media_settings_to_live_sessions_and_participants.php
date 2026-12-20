<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_sessions', function (Blueprint $table) {
            $table->boolean('patients_can_share_camera')->default(true)->after('requires_admin_approval');
            $table->string('screen_share_mode', 20)->default('ask_first')->after('patients_can_share_camera');
        });

        Schema::table('live_participants', function (Blueprint $table) {
            $table->boolean('can_publish_video')->default(true)->after('can_publish_audio');
            $table->boolean('can_publish_screen')->default(false)->after('can_publish_video');
        });
    }

    public function down(): void
    {
        Schema::table('live_participants', function (Blueprint $table) {
            $table->dropColumn(['can_publish_video', 'can_publish_screen']);
        });

        Schema::table('live_sessions', function (Blueprint $table) {
            $table->dropColumn(['patients_can_share_camera', 'screen_share_mode']);
        });
    }
};
