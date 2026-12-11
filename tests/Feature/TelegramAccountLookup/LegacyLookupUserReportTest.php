<?php

declare(strict_types=1);

namespace Tests\Feature\TelegramAccountLookup;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Levant Link mapping report.
 *
 * It classifies and it writes nothing. Overwriting a HELPER link automatically
 * would silently move a Telegram identity from one employee to another, which is
 * exactly the decision a human has to make.
 */
final class LegacyLookupUserReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_classifies_every_row_and_changes_nothing(): void
    {
        $ready = User::factory()->create(['email' => 'ready@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $already = User::factory()->create(['email' => 'already@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $already->forceFill(['telegram_chat_id' => '200'])->save();
        $chatOwner = User::factory()->create(['email' => 'owner@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $chatOwner->forceFill(['telegram_chat_id' => '300'])->save();
        $otherChat = User::factory()->create(['email' => 'otherchat@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $otherChat->forceFill(['telegram_chat_id' => '999'])->save();
        // Exists, and wants a chat id that owner@ already holds.
        User::factory()->create(['email' => 'wants300@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $disabled = User::factory()->create(['email' => 'disabled@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $disabled->forceFill(['disabled_at' => now()])->save();

        $path = $this->csv([
            ['100', 'ready@example.test'],
            ['200', 'already@example.test'],
            ['300', 'wants300@example.test'],       // chat id belongs to owner@
            ['400', 'otherchat@example.test'],      // user already has chat 999
            ['500', 'nobody@example.test'],
            ['600', 'disabled@example.test'],
            ['not-a-number', 'ready@example.test'],
            ['100', 'ready@example.test'],          // repeated chat id in the file
        ]);

        $report = $this->report($path);

        $this->assertSame([
            'already_linked' => 1,
            'conflict_chat' => 1,
            'conflict_user' => 1,
            'disabled' => 1,
            'invalid' => 2,
            'ready' => 1,
            'unmatched' => 1,
        ], $report['summary']);

        // Nothing moved.
        $this->assertSame('200', $already->fresh()->telegram_chat_id);
        $this->assertSame('300', $chatOwner->fresh()->telegram_chat_id);
        $this->assertSame('999', $otherChat->fresh()->telegram_chat_id);
        $this->assertNull($ready->fresh()->telegram_chat_id, 'a ready row must still be applied by hand');
    }

    public function test_the_json_summary_reports_each_bucket(): void
    {
        User::factory()->create(['email' => 'ready@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $path = $this->csv([
            ['100', 'ready@example.test'],
            ['500', 'nobody@example.test'],
        ]);

        $report = $this->report($path);

        $this->assertSame(1, $report['summary']['ready']);
        $this->assertSame(1, $report['summary']['unmatched']);
    }

    public function test_a_user_without_the_lookup_permission_is_flagged_rather_than_ready(): void
    {
        $user = User::factory()->create(['email' => 'nolookup@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $id = DB::table('platform_permissions')
            ->where('key', PlatformPermissionService::TELEGRAM_LOOKUP_USE)->value('id');
        DB::table('platform_role_permissions')
            ->where('role', $user->role)->where('permission_id', $id)->delete();

        $path = $this->csv([['100', 'nolookup@example.test']]);

        $this->assertSame(1, $this->report($path)['summary']['no_permission']);
    }

    public function test_an_email_is_matched_case_insensitively(): void
    {
        User::factory()->create(['email' => 'mixed@example.test', 'role' => User::ROLE_EMPLOYEE]);
        $path = $this->csv([['100', 'MiXeD@Example.TEST']]);

        $this->assertSame(1, $this->report($path)['summary']['ready']);
    }

    public function test_a_file_without_the_expected_header_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'll').'.csv';
        file_put_contents($path, "chat,mail\n100,x@y.z\n");

        $this->artisan('telegram-lookup:report-legacy-users', ['file' => $path])->assertFailed();
    }

    public function test_a_missing_file_is_refused(): void
    {
        $this->artisan('telegram-lookup:report-legacy-users', ['file' => 'no/such/file.csv'])->assertFailed();
    }

    /** @param list<array{0:string,1:string}> $rows */
    private function csv(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'llmap').'.csv';
        $lines = ['telegram_chat_id,email'];
        foreach ($rows as [$chatId, $email]) {
            $lines[] = $chatId.','.$email;
        }
        file_put_contents($path, implode("\n", $lines)."\n");

        return $path;
    }

    /**
     * Runs the report and decodes it. Reading the JSON beats matching output
     * substrings: the assertion then names the bucket rather than a formatting
     * accident.
     *
     * @return array{summary:array<string,int>,rows:list<array<string,mixed>>}
     */
    private function report(string $path): array
    {
        $exit = Artisan::call(
            'telegram-lookup:report-legacy-users',
            ['file' => $path, '--json' => true],
        );
        $this->assertSame(0, $exit);

        $decoded = json_decode(Artisan::output(), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
