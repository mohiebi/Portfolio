<?php

use App\Models\User;
use App\Notifications\TaskDeadlineReminder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $readAt = now();

        DB::table('tasks')
            ->select(['id', 'user_id'])
            ->where(function ($query): void {
                $query->where('status', 'done')->orWhere('complete', true);
            })
            ->chunkById(500, function (Collection $tasks) use ($readAt): void {
                foreach ($tasks->groupBy('user_id') as $userId => $userTasks) {
                    DB::table('notifications')
                        ->where('notifiable_type', User::class)
                        ->where('notifiable_id', $userId)
                        ->where('type', TaskDeadlineReminder::class)
                        ->whereIn('data->task_id', $userTasks->pluck('id'))
                        ->whereNull('read_at')
                        ->update(['read_at' => $readAt]);
                }
            });
    }

    public function down(): void
    {
        // Existing and automatically read notifications cannot be distinguished.
    }
};
