<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trip_user', fn (Blueprint $table) => $table->string('role', 12)->default('editor'));
        Schema::table('users', function (Blueprint $table) {
            $table->json('countdown_trip_ids')->nullable();
            $table->boolean('countdown_birthdays')->default(false);
        });

        // Freeze the existing public audience's selection at the time of upgrade.
        DB::table('users')->whereNotNull('countdown_share_token')->select('id')->chunkById(100, function ($users) {
            foreach ($users as $user) {
                $ids = DB::table('trips')->whereDate('start_date', '>', today())->where(fn ($q) => $q
                    ->where('user_id', $user->id)->orWhereIn('id', DB::table('trip_user')->where('user_id', $user->id)->select('trip_id')))
                    ->pluck('id');
                DB::table('users')->where('id', $user->id)->update(['countdown_trip_ids' => $ids->toJson(), 'countdown_birthdays' => true]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['countdown_trip_ids', 'countdown_birthdays']));
        Schema::table('trip_user', fn (Blueprint $table) => $table->dropColumn('role'));
    }
};
