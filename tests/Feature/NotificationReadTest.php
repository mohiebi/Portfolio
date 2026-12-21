<?php

namespace Tests\Feature;

use App\Models\Task;
use App\Models\User;
use App\Notifications\TaskDeadlineReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Resend\Laravel\Facades\Resend;
use Tests\TestCase;

class NotificationReadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $emails = Mockery::mock();
        $emails->shouldReceive('send')->zeroOrMoreTimes();

        Resend::shouldReceive('emails')
            ->zeroOrMoreTimes()
            ->andReturn($emails);
    }

    public function test_user_can_mark_their_own_notification_as_read(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->create([
            'complete' => false,
            'status' => Task::STATUS_OPEN,
            'deadline' => now(),
        ]);

        $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));

        $notification = $user->notifications()->firstOrFail();

        $this->actingAs($user)
            ->put(route('notification.seen', ['notification' => $notification->id]))
            ->assertRedirect();

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_user_cannot_mark_another_users_notification_as_read(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = Task::factory()->for($otherUser)->create([
            'complete' => false,
            'status' => Task::STATUS_OPEN,
            'deadline' => now(),
        ]);

        $otherUser->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));

        $notification = $otherUser->notifications()->firstOrFail();

        $this->actingAs($user)
            ->put(route('notification.seen', ['notification' => $notification->id]))
            ->assertForbidden();

        $this->assertNull($notification->fresh()->read_at);
    }

    public function test_user_can_mark_all_their_notifications_as_read(): void
    {
        $user = User::factory()->create();

        foreach (range(1, 3) as $ignored) {
            $task = Task::factory()->for($user)->create([
                'complete' => false,
                'status' => Task::STATUS_OPEN,
                'deadline' => now(),
            ]);

            $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));
        }

        $this->assertSame(3, $user->unreadNotifications()->count());

        $this->actingAs($user)
            ->put(route('notification.seen-all'))
            ->assertRedirect();

        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->assertSame(3, $user->notifications()->whereNotNull('read_at')->count());
    }

    public function test_marking_all_as_read_does_not_touch_another_users_notifications(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = Task::factory()->for($otherUser)->create([
            'complete' => false,
            'status' => Task::STATUS_OPEN,
            'deadline' => now(),
        ]);

        $otherUser->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));

        $this->actingAs($user)
            ->put(route('notification.seen-all'))
            ->assertRedirect();

        $this->assertSame(1, $otherUser->unreadNotifications()->count());
    }

    public function test_marking_all_as_read_keeps_the_original_read_timestamp(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->for($user)->create([
            'complete' => false,
            'status' => Task::STATUS_OPEN,
            'deadline' => now(),
        ]);

        $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));

        $notification = $user->notifications()->firstOrFail();
        $notification->markAsRead();
        $readAt = $notification->fresh()->read_at;

        $this->travel(1)->hour();

        $this->actingAs($user)
            ->put(route('notification.seen-all'))
            ->assertRedirect();

        $this->assertTrue($notification->fresh()->read_at->equalTo($readAt));
    }

    public function test_guest_cannot_mark_all_notifications_as_read(): void
    {
        $this->put(route('notification.seen-all'))
            ->assertRedirect(route('login'));
    }

    public function test_completing_a_task_reads_all_its_reminders_for_the_owner(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = $this->openTask($user);
        $unrelatedTask = $this->openTask($user);

        $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_WARNING));
        $alreadyRead = $user->notifications()->firstOrFail();
        $alreadyRead->markAsRead();
        $readAt = $alreadyRead->read_at;
        $this->travel(1)->hour();

        $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));
        $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_OVERDUE));
        $user->notify(new TaskDeadlineReminder($unrelatedTask, TaskDeadlineReminder::STAGE_WARNING));
        $otherUser->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_WARNING));

        $this->actingAs($user)
            ->patchJson(route('taskmanager-status', $task), ['status' => Task::STATUS_IN_PROGRESS])
            ->assertOk();
        $this->assertSame(3, $user->unreadNotifications()->count());

        $this->patchJson(route('taskmanager-status', $task), ['status' => Task::STATUS_DONE])
            ->assertOk()
            ->assertJsonPath('task.status', Task::STATUS_DONE);

        $this->assertSame($unrelatedTask->id, $user->unreadNotifications()->sole()->data['task_id']);
        $this->assertSame(3, $user->notifications()->read()->count());
        $this->assertTrue($alreadyRead->fresh()->read_at->equalTo($readAt));
        $this->assertSame(1, $otherUser->unreadNotifications()->count());

        $this->get(route('taskmanager.index'))
            ->assertInertia(fn (Assert $page) => $page->where('auth.user.unread_notifications_count', 1));
    }

    public function test_completing_a_parent_reads_reminders_for_its_subtasks(): void
    {
        $user = User::factory()->create();
        $parent = $this->openTask($user);
        $child = $this->openTask($user, $parent);

        foreach ([$parent, $child] as $task) {
            $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));
        }

        $this->actingAs($user)
            ->patchJson(route('taskmanager-status', $parent), ['status' => Task::STATUS_DONE])
            ->assertOk();

        $this->assertSame(0, $user->unreadNotifications()->count());
        $this->assertSame(2, $user->notifications()->read()->count());
    }

    public function test_completing_a_subtask_reads_only_its_reminders_until_the_parent_is_also_done(): void
    {
        $user = User::factory()->create();
        $parent = $this->openTask($user);
        $firstChild = $this->openTask($user, $parent);
        $lastChild = $this->openTask($user, $parent);

        foreach ([$parent, $firstChild, $lastChild] as $task) {
            $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));
        }

        $this->actingAs($user)
            ->patchJson(route('taskmanager.subtasks.update', [$parent, $firstChild]), ['status' => Task::STATUS_DONE])
            ->assertOk()
            ->assertJsonPath('task.status', Task::STATUS_IN_PROGRESS);

        $this->assertEqualsCanonicalizing(
            [$parent->id, $lastChild->id],
            $user->unreadNotifications()->get()->pluck('data.task_id')->all(),
        );

        $this->patchJson(route('taskmanager.subtasks.update', [$parent, $lastChild]), ['status' => Task::STATUS_DONE])
            ->assertOk()
            ->assertJsonPath('task.status', Task::STATUS_DONE);

        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_completing_a_task_through_the_edit_form_reads_its_reminders(): void
    {
        $user = User::factory()->create();
        $task = $this->openTask($user);
        $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));

        $this->actingAs($user)
            ->put(route('taskmanager.update', $task), ['title' => $task->title, 'complete' => true])
            ->assertRedirect(route('taskmanager.show', $task));

        $this->assertSame(0, $user->unreadNotifications()->count());
    }

    public function test_backfill_reads_reminders_for_tasks_that_were_already_done(): void
    {
        $user = User::factory()->create();
        $doneByStatus = Task::factory()->for($user)->create(['status' => Task::STATUS_DONE, 'complete' => false]);
        $doneByFlag = Task::factory()->for($user)->create(['status' => Task::STATUS_OPEN, 'complete' => true]);
        $open = $this->openTask($user);

        foreach ([$doneByStatus, $doneByFlag, $open] as $task) {
            $user->notify(new TaskDeadlineReminder($task, TaskDeadlineReminder::STAGE_DUE));
        }

        $migration = require database_path('migrations/2026_12_21_132949_mark_completed_task_notifications_as_read.php');
        $migration->up();

        $this->assertSame($open->id, $user->unreadNotifications()->sole()->data['task_id']);
        $this->assertSame(2, $user->notifications()->read()->count());
    }

    private function openTask(User $user, ?Task $parent = null): Task
    {
        return Task::factory()->for($user)->create([
            'parent_id' => $parent?->id,
            'complete' => false,
            'status' => Task::STATUS_OPEN,
        ]);
    }
}
