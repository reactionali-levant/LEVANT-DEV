<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What the Requests pages call a request, in the language of what happened.
 *
 * Both surfaces used to show storage words, and not even the same ones: the
 * assigned view fell through to «منجز» because `forOperator()` carried no
 * stage, while «مركز الطلبات» showed «مكتمل» because `forAdmin()` did. Same
 * request, same moment, two words, and neither said whether the device had been
 * stopped.
 *
 * These assert through the HTTP payload rather than against the presenter,
 * because the defect was never in a label function — it was in which projection
 * a page happened to receive.
 */
final class RequestStatusPresentationTest extends TestCase
{
    use RefreshDatabase;

    private IntakeOperator $operator;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->operator = IntakeOperator::create([
            'user_id' => $this->owner->id,
            'telegram_id' => '7900001',
            'is_active' => true,
        ]);
    }

    /** @return list<array{0:string,1:string,2:string}> */
    public static function terminalWording(): array
    {
        return [
            'fault done' => ['fault', IntakeSubmission::STATUS_DONE, 'تم حل العطل'],
            'fault not done' => ['fault', IntakeSubmission::STATUS_NOT_DONE, 'لم يتم حل العطل'],
            'password done' => ['password_change', IntakeSubmission::STATUS_DONE, 'تم تغيير كلمة المرور'],
            'password not done' => ['password_change', IntakeSubmission::STATUS_NOT_DONE, 'لم يتم تغيير كلمة المرور'],
            'stop done' => ['device_stop', IntakeSubmission::STATUS_DONE, 'تم إيقاف الجهاز'],
            'stop not done' => ['device_stop', IntakeSubmission::STATUS_NOT_DONE, 'لم يتم إيقاف الجهاز'],
            'temp stop done' => ['device_temporary_stop', IntakeSubmission::STATUS_DONE, 'تم الإيقاف المؤقت للجهاز'],
            'reactivation done' => ['stopped_device_reactivation', IntakeSubmission::STATUS_DONE, 'تمت إعادة تفعيل الجهاز'],
            'activation done' => ['new_activation', IntakeSubmission::STATUS_DONE, 'تم التفعيل'],
            'activation not done' => ['new_activation', IntakeSubmission::STATUS_NOT_DONE, 'لم يتم التفعيل'],
        ];
    }

    #[DataProvider('terminalWording')]
    public function test_a_finished_request_is_named_after_what_happened(string $command, string $status, string $expected): void
    {
        $submission = $this->submission($command, 'PRS'.substr(md5($command.$status), 0, 5), ['status' => $status]);
        $this->loginAsOwner();

        // A New Activation is nobody's Operator work (2026-10-16), so it is
        // read where its history lives: the administrator's overview.
        $row = $this->rowFrom(IntakeSubmission::isOperatorWork($command) ? 'assigned' : 'admin_overview', $submission);

        $this->assertSame($expected, $row['display_status']);
        $this->assertSame(
            $status === IntakeSubmission::STATUS_DONE ? 'ok' : 'error',
            $row['display_status_tone'],
        );
        // The storage word is still sent — the page must not have to guess it
        // back — but it is no longer what a person reads.
        $this->assertSame($status, $row['status']);
    }

    public function test_an_unapproved_request_names_the_approval_it_is_waiting_for(): void
    {
        $submission = $this->submission('fault', 'PRSA2345', [
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);
        $this->loginAsOwner();

        $row = $this->rowFrom('assigned', $submission);

        $this->assertSame('بانتظار موافقة المشرف', $row['display_status']);
        $this->assertSame('waiting', $row['display_status_tone']);
    }

    public function test_a_rejected_request_reads_as_rejected_not_as_unfinished(): void
    {
        $submission = $this->submission('fault', 'PRSB2345', [
            'approval_status' => IntakeSubmission::APPROVAL_REJECTED,
            'rejection_reason' => 'خارج النطاق',
        ]);
        $this->loginAsOwner();

        $this->assertSame('مرفوض', $this->rowFrom('assigned', $submission)['display_status']);
    }

    public function test_a_request_being_worked_reads_as_in_progress(): void
    {
        $submission = $this->submission('device_stop', 'PRSC2345');
        $this->loginAsOwner();

        $row = $this->rowFrom('assigned', $submission);

        $this->assertSame('قيد المعالجة', $row['display_status']);
        $this->assertSame('active', $row['display_status_tone']);
    }

    public function test_both_surfaces_say_the_same_thing_about_the_same_request(): void
    {
        // The actual defect: «منجز» on one page and «مكتمل» on the other, for
        // one row that had not moved.
        $submission = $this->submission('device_stop', 'PRSD2345', ['status' => IntakeSubmission::STATUS_DONE]);
        $this->loginAsOwner();

        $assigned = $this->rowFrom('assigned', $submission);
        $overview = $this->rowFrom('admin_overview', $submission);

        $this->assertSame($assigned['display_status'], $overview['display_status']);
        $this->assertSame('تم إيقاف الجهاز', $overview['display_status']);
        $this->assertSame($assigned['stage'], $overview['stage']);
    }

    public function test_the_offered_actions_are_named_after_the_request_type(): void
    {
        $submission = $this->submission('device_temporary_stop', 'PRSE2345');
        $this->loginAsOwner();

        $actions = $this->rowFrom('assigned', $submission)['available_actions'];

        $this->assertSame(
            ['تم الإيقاف المؤقت للجهاز', 'لم يتم الإيقاف المؤقت للجهاز'],
            array_column($actions, 'label'),
        );
        $this->assertSame(['done', 'not_done'], array_column($actions, 'key'));
        // No third generic choice: reverting a finished request is not offered.
        $this->assertCount(2, $actions);
    }

    /**
     * Was: the Operator saw a New Activation in their queue with nothing to
     * press on it. Since 2026-10-16 it is not Operator work at all, so it is
     * not in their queue — even a row filed with them as its owner — and the
     * administrator still reads it, with nothing to press, in the overview.
     */
    public function test_a_new_activation_is_not_in_the_operators_queue(): void
    {
        $submission = $this->submission('new_activation', 'PRSF2345');
        $fault = $this->submission('fault', 'PRSF2346');
        $this->loginAsOwner();

        $assigned = array_column($this->getJson('/api/platform/requests?view=assigned')->assertOk()->json('items'), 'id');
        $this->assertNotContains($submission->id, $assigned);
        $this->assertContains($fault->id, $assigned, 'the control: their own fault is listed');

        $this->assertSame('new_activation', $this->rowFrom('admin_overview', $submission)['type']);
    }

    // ---- fixture -------------------------------------------------------------

    /** @param array<string,mixed> $overrides */
    private function submission(string $command, string $reference, array $overrides = []): IntakeSubmission
    {
        return IntakeSubmission::create(array_merge([
            'reference' => $reference,
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => '700',
            'sender_telegram_id' => '5100123',
            'sender_label' => 'المرسل',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_NOT_REQUIRED,
            'owner_operator_id' => $this->operator->id,
        ], $overrides));
    }

    /** @return array<string,mixed> */
    private function rowFrom(string $view, IntakeSubmission $submission): array
    {
        $items = $this->getJson('/api/platform/requests?view='.$view)->assertOk()->json('items');
        foreach ($items as $item) {
            if ((int) ($item['id'] ?? 0) === (int) $submission->id) {
                return $item;
            }
        }

        $this->fail("the {$view} view did not carry the request");
    }

    private function loginAsOwner(): void
    {
        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($this->owner);
        $service->confirmSetup($this->owner, $this->totpCodeFor($payload['secret']));

        $this->actingAs($this->owner->fresh());
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buffer = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buffer = ($buffer << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buffer >> $bits) & 0xFF);
            }
        }
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
