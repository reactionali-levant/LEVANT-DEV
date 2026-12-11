<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\StopDueReminder;

use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder;
use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Audit\AuditEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Intake\StopDueReminderFixture;
use Tests\TestCase;

/**
 * Which stop requests are armed for a near-due reminder, on what date, and
 * against which due date — through the real filing, approval and conversion
 * flows, and beside the monthly due-date rollover.
 *
 * Every request here is filed on 2026-10-18.
 */
final class StopDueReminderQualificationTest extends TestCase
{
    use RefreshDatabase;
    use StopDueReminderFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpStopDueFixture();
    }

    /** @return iterable<string,array{string,string,string,?int}> */
    public static function window(): iterable
    {
        foreach (['menu:stop' => 'device_stop', 'menu:tempstop' => 'device_temporary_stop'] as $menu => $command) {
            yield "{$command}, due today" => [$menu, $command, '2026-10-18', 0];
            yield "{$command}, due tomorrow" => [$menu, $command, '2026-10-19', 1];
            yield "{$command}, due in two days" => [$menu, $command, '2026-10-20', 2];
            yield "{$command}, due in three days" => [$menu, $command, '2026-10-21', 3];
            yield "{$command}, due in four days" => [$menu, $command, '2026-10-22', null];
            yield "{$command}, due yesterday" => [$menu, $command, '2026-10-17', null];
        }
    }

    #[DataProvider('window')]
    public function test_a_stop_is_armed_only_inside_the_window(string $menu, string $command, string $due, ?int $days): void
    {
        $this->dueOn($due);

        $submission = $this->fileStop($menu);

        $this->assertSame($command, $submission->command);
        $reminder = $this->reminderFor($submission);
        if ($days === null) {
            $this->assertNull($reminder, 'a request outside the window was armed');
            $this->assertSame(0, $this->audits('intake.stop_due_reminder.armed'));

            return;
        }

        $this->assertNotNull($reminder, 'a request inside the window was not armed');
        $this->assertSame([
            'command' => $command,
            'command_revision' => 0,
            'account_number' => self::ACCOUNT,
            'starlink_account_id' => $this->account->id,
            'payment_due_date' => $due,
            'qualified_on' => '2026-10-18',
            'days_until_due' => $days,
            'status' => IntakeStopDueReminder::STATUS_ACTIVE,
        ], [
            'command' => $reminder->command,
            'command_revision' => $reminder->command_revision,
            'account_number' => $reminder->account_number,
            'starlink_account_id' => $reminder->starlink_account_id,
            'payment_due_date' => $reminder->payment_due_date->format('Y-m-d'),
            'qualified_on' => $reminder->qualified_on->format('Y-m-d'),
            'days_until_due' => $reminder->days_until_due,
            'status' => $reminder->status,
        ]);
        // Armed while the request waits on its Supervisor, and not yet owed to anybody.
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($reminder->next_reminder_at);
        $this->assertSame(1, $this->audits('intake.stop_due_reminder.armed'));
    }

    public function test_a_missing_due_date_arms_nothing(): void
    {
        $this->dueOn(null);

        $this->assertNull($this->reminderFor($this->fileStop()));
    }

    /** @return iterable<string,array{string}> */
    public static function unreadable(): iterable
    {
        yield 'text' => ['قريباً'];
        yield 'a billing day' => ['20'];
        yield 'not a date' => ['2026-02-30'];
    }

    #[DataProvider('unreadable')]
    public function test_an_unreadable_due_date_arms_nothing(string $stored): void
    {
        $this->dueOn($stored);

        $submission = $this->fileStop();

        $this->assertNull($this->reminderFor($submission));
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status, 'an unreadable date must not break the filing');
    }

    /** The billing day is PR #75's input, never this feature's: tomorrow's billing day with no due date is nothing. */
    public function test_the_billing_day_alone_is_never_used(): void
    {
        DB::table('starlink_accounts')->where('id', $this->account->id)->update(['payment_date' => '19', 'payment_due_date' => null]);

        $this->assertNull($this->reminderFor($this->fileStop()));
    }

    /** @return iterable<string,array{string}> */
    public static function otherTypes(): iterable
    {
        yield 'fault' => ['menu:fault'];
        yield 'reactivation' => ['menu:reactivate'];
    }

    #[DataProvider('otherTypes')]
    public function test_no_other_request_type_is_armed(string $menu): void
    {
        $this->dueOn('2026-10-19');

        // #72 rejects a reactivation of an already-active device as a no-op.
        // Make that provider state genuinely stopped so this test still proves
        // only the reminder boundary, not the no-op rule.
        if ($menu === 'menu:reactivate') {
            $this->account->forceFill(['service_status' => InventoryServiceStatus::INACTIVE])->save();
        }

        $submission = $this->fileStop($menu);

        $this->assertNotContains($submission->command, ['device_stop', 'device_temporary_stop']);
        $this->assertNull($this->reminderFor($submission));
    }

    /**
     * Late on the 17th in UTC is already the 18th in Damascus. A due date on
     * the 21st is three days away on the application calendar and four on
     * UTC's — and the application calendar decides.
     */
    public function test_the_request_day_is_the_application_calendar_day(): void
    {
        config()->set('app.timezone', 'Asia/Damascus');
        $this->travelTo(CarbonImmutable::parse('2026-10-17 22:30:00', 'UTC'));
        $this->dueOn('2026-10-21');

        $reminder = $this->reminderFor($this->fileStop());

        $this->assertNotNull($reminder);
        $this->assertSame('2026-10-18', $reminder->qualified_on->format('Y-m-d'));
        $this->assertSame(3, $reminder->days_until_due);
        $this->assertSame('Asia/Damascus', $reminder->business_timezone);
    }

    public function test_the_same_instant_on_a_utc_calendar_is_four_days_and_arms_nothing(): void
    {
        // The control for the test above: what changed the answer is the zone.
        $this->travelTo(CarbonImmutable::parse('2026-10-17 22:30:00', 'UTC'));
        $this->dueOn('2026-10-21');

        $this->assertNull($this->reminderFor($this->fileStop()));
    }

    /**
     * The one hook this feature has at filing is the shared submission
     * service. That is enough only because the bot's legacy finalize never
     * writes a stop — pinned here, so a change that lets it would be seen.
     */
    public function test_with_the_entity_bound_flow_off_no_stop_is_written_anywhere_else(): void
    {
        config()->set('starlink_intake.entity_bound.enabled', false);

        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap(self::SENDER, 'menu:stop'));
        $bot->handle($this->message(self::SENDER, self::ACCOUNT));
        $bot->handle($this->message(self::SENDER, 'الجهاز لم يعد مستخدماً'));

        $this->assertSame(0, IntakeSubmission::query()->count());

        // The control: the same Sender, the same device, the flow on — filed and armed.
        $this->resetConversations();
        config()->set('starlink_intake.entity_bound.enabled', true);
        $this->assertNotNull($this->reminderFor($this->fileStop()));
    }

    /** A request that becomes a stop through an approved conversion is judged on the day of that approval. */
    public function test_a_conversion_into_a_stop_is_evaluated_when_it_is_approved(): void
    {
        $this->travelTo($this->at('2026-10-10 09:00'));
        $fault = $this->fileStop('menu:fault');
        $this->assertNull($this->reminderFor($fault));

        $this->travelTo($this->at('2026-10-18 09:00'));
        $this->convert($fault, 's', $this->owner);
        // Proposed, not approved: nothing is armed for a type that is not yet the request's.
        $this->assertNull($this->reminderFor($fault));

        $this->approve($fault);

        $reminder = $this->reminderFor($fault);
        $this->assertNotNull($reminder);
        $this->assertSame('device_stop', $reminder->command);
        $this->assertSame(1, $reminder->command_revision);
        $this->assertSame('2026-10-18', $reminder->qualified_on->format('Y-m-d'));
        $this->assertSame(2, $reminder->days_until_due);
        $this->assertSame('conversion_approved', $this->auditMetadata('intake.stop_due_reminder.armed')['trigger'] ?? null);
    }

    public function test_a_conversion_into_a_stop_approved_too_early_arms_nothing(): void
    {
        $this->travelTo($this->at('2026-10-10 09:00'));
        $fault = $this->fileStop('menu:fault');
        $this->convert($fault, 's', $this->owner);

        $this->travelTo($this->at('2026-10-16 09:00'));
        $this->approve($fault);

        $this->assertSame('device_stop', $fault->fresh()->command);
        $this->assertNull($this->reminderFor($fault), 'four days ahead on the day of approval does not qualify');
    }

    // ---- the snapshot and the monthly rollover ---------------------------------------------

    /**
     * Qualified on 18 October against the 20th; on 1 November the rollover
     * moves the account to 20 November. The reminder keeps chasing the 20th of
     * October — and the rollover is not held up or undone by it.
     */
    public function test_the_snapshot_survives_the_monthly_rollover_and_neither_fights_the_other(): void
    {
        $submission = $this->fileStop();
        $this->approve($submission);
        $reminder = $this->reminderFor($submission);
        $this->assertCount(1, $this->warningsTo(self::OWNER));

        $this->travelTo($this->at('2026-11-01 00:10'));
        $this->artisan('accounts:refresh-current-due-dates')
            ->expectsOutputToContain('changed: 1')
            ->assertSuccessful();
        $this->assertSame('2026-11-20', substr((string) DB::table('starlink_accounts')->where('id', $this->account->id)->value('payment_due_date'), 0, 10));

        $this->travelTo($this->at('2026-11-01 01:00'));
        $this->sweep();

        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(2, $warnings);
        $this->assertStringContainsString('2026-10-20', $warnings[1]);
        $this->assertStringNotContainsString('2026-11-20', $warnings[1]);
        $this->assertStringContainsString('مضى تاريخ استحقاقه', $warnings[1]);
        $fresh = $reminder->fresh();
        $this->assertSame('2026-10-20', $fresh->payment_due_date->format('Y-m-d'));
        $this->assertSame(IntakeStopDueReminder::STATUS_ACTIVE, $fresh->status);

        // And the reminder wrote nothing back: the account still holds November.
        $this->assertSame('2026-11-20', substr((string) DB::table('starlink_accounts')->where('id', $this->account->id)->value('payment_due_date'), 0, 10));
        $this->travelTo($this->at('2026-11-02 00:10'));
        $this->artisan('accounts:refresh-current-due-dates')->expectsOutputToContain('changed: 0')->assertSuccessful();
    }

    private function audits(string $action): int
    {
        return AuditEvent::query()->where('action', $action)->count();
    }

    /** @return array<string,mixed> */
    private function auditMetadata(string $action): array
    {
        return (array) (AuditEvent::query()->where('action', $action)->latest('id')->first()?->metadata ?? []);
    }
}
