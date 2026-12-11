<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTaskDelivery;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUpDelivery;
use App\Modules\StarlinkIntake\Services\Commands\PublicRequestTypes;
use App\Modules\StarlinkIntake\Services\Lifecycle\CompletionCardCopy;
use App\Modules\StarlinkIntake\Services\SupplierHandoff\SupplierHandoffCopy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * A requester never hears about the supplier/payment workflow (owner,
 * 2026-10-04): not «عليه دفع», not «تم الدفع», not «المورد», not a card.
 *
 * The behavioural half lives beside each workflow — `SupplierHandoffTest`
 * (a «✅» sends the ordinary completion and nothing else, a «❌» sends
 * nothing), `SupplierTaskTest` and `ReactivationPaymentFollowUpTest` (the
 * requester's chat receives nothing). This file is the structural half: it
 * ENUMERATES every place in the intake module that can address a requester's
 * chat, so a new requester delivery cannot appear without somebody reading
 * it against `SupplierHandoffTest::REQUESTER_NEVER_READS`; and it pins that
 * the two supplier workflows without a requester have no way to reach one.
 */
final class RequesterPrivacyInvariantTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every intake file that reads the requester's chat id
     * (`sender_telegram_id`), and why. A new entry is a new road to a
     * requester's phone: add it here only after reading what it sends.
     *
     * @var array<string,string>
     */
    private const REQUESTER_CHAT_READERS = [
        'Console/Commands/VerifyIntakeIdentitiesCommand.php' => 'diagnostics: reports identity drift, sends nothing',
        'Http/Controllers/Admin/IntakeSubmissionController.php' => 'admin read: the chat id on an admin page',
        'Http/Resources/IntakeSubmissionResource.php' => 'admin read',
        'Models/IntakeSubmission.php' => 'the column itself',
        'Services/ActivationCompletionNotifier.php' => 'sends: a New Activation\'s ordinary result',
        'Services/ActivationOperationsQueryService.php' => 'read: who filed, for the activation views',
        'Services/ActivationReconciliationService.php' => 'read: reconciliation of activation deliveries',
        'Services/Approval/SupervisorApprovalAuthority.php' => 'read: who filed, for the self-approval rule',
        'Services/EntityBound/RequestAttributionService.php' => 'read: attributing a request to its filer',
        'Services/EntityBound/SenderRequestSubmissionService.php' => 'writes it when a request is filed',
        'Services/Identity/IntakeIdentityVerifier.php' => 'diagnostics',
        'Services/Identity/SenderIdentityService.php' => 'read: the Sender identity',
        'Services/IntakeApprovalService.php' => 'sends: the Supervisor\'s approval or rejection',
        'Services/IntakeBotService.php' => 'sends: the requester\'s own wizard and inquiries',
        'Services/IntakeSubmissionForwardingService.php' => 'read: the request forwarded to its group',
        'Services/Lifecycle/RequestCompletionService.php' => 'sends: the ordinary completion (customerCompleted)',
        'Services/Lifecycle/RequestStatusNotifier.php' => 'sends: status and customer-note updates',
        'Services/SupplierHandoff/SupplierHandoffDeliveryService.php' => 'sends: ONLY the ordinary completion a «✅» made — customerCompleted',
        'Services/Telegram/IntakeMessageCatalog.php' => 'formats: never addresses a chat by itself',
        'Services/Telegram/RequestNoticeRelay.php' => 'read: whose support relay a notice already sent may be copied into; it sends to relay topics only, never to the requester',
    ];

    public function test_every_road_to_a_requester_s_chat_is_one_somebody_reviewed(): void
    {
        $root = base_path('app/Modules/StarlinkIntake');
        $found = [];
        foreach ((new Finder)->files()->in($root)->name('*.php')->exclude('Database') as $file) {
            if (str_contains($file->getContents(), 'sender_telegram_id')) {
                $found[] = str_replace('\\', '/', $file->getRelativePathname());
            }
        }
        sort($found);
        $pinned = array_keys(self::REQUESTER_CHAT_READERS);
        sort($pinned);

        $this->assertSame($pinned, $found, 'a file started (or stopped) reading the requester\'s chat: review what it sends and update the list');
    }

    public function test_the_supplier_workflows_without_a_requester_have_no_way_to_reach_one(): void
    {
        // Supplier tasks: no requester recipient, and nothing reads a requester chat.
        $this->assertSame(['supplier', 'operator'], IntakeSupplierTaskDelivery::RECIPIENTS);
        $this->assertNoRequesterIn('app/Modules/StarlinkIntake/Services/SupplierTask');

        // Reactivation payment follow-ups: the same.
        $recipients = array_values(array_filter(
            (new ReflectionClass(ReactivationPaymentFollowUpDelivery::class))->getConstants(),
            fn (mixed $value, string $name): bool => str_starts_with($name, 'TO_'),
            ARRAY_FILTER_USE_BOTH,
        ));
        sort($recipients);
        $this->assertSame(['operator', 'supplier'], $recipients);
        $this->assertNoRequesterIn('app/Modules/StarlinkIntake/Services/ReactivationPayment');
    }

    public function test_the_handoff_copy_has_nothing_for_a_requester(): void
    {
        $methods = array_map(
            fn (ReflectionMethod $method): string => $method->getName(),
            (new ReflectionClass(SupplierHandoffCopy::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        );

        $this->assertSame([], array_values(array_filter($methods, fn (string $name): bool => stripos($name, 'requester') !== false || stripos($name, 'customer') !== false)), 'the requester progress copy is gone and nothing replaced it');
        // In no string the code can send — the class's own comments may name
        // the sentence it removed.
        $literals = array_filter(
            token_get_all((string) file_get_contents(base_path('app/Modules/StarlinkIntake/Services/SupplierHandoff/SupplierHandoffCopy.php'))),
            fn (mixed $token): bool => is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true),
        );
        foreach ($literals as $literal) {
            $this->assertStringNotContainsString('تسوية الدفع', $literal[1]);
            $this->assertStringNotContainsString('قيد المتابعة', $literal[1]);
        }
        $this->assertNotSame([], $literals, 'the control: the copy has string literals to look at');
    }

    /**
     * What a «✅» sends the requester is the ordinary completion — so every
     * completion wording, of every request type and both outcomes, must
     * itself be free of the supplier/payment workflow.
     */
    public function test_no_ordinary_completion_mentions_the_supplier_or_a_payment(): void
    {
        $copy = app(CompletionCardCopy::class);
        foreach (PublicRequestTypes::keys() as $command) {
            foreach ([IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE] as $status) {
                $submission = new IntakeSubmission;
                $submission->forceFill([
                    'reference' => 'REQP0001', 'command' => $command, 'identifier_type' => 'account_number',
                    'identifier_value' => '271', 'status' => $status,
                    'payload' => $command === 'plan_change' ? ['current_package' => '100gb', 'target_package' => 'unlimited'] : [],
                ]);

                $text = $copy->customerCompleted($submission, $status);
                foreach (SupplierHandoffTest::REQUESTER_NEVER_READS as $word) {
                    $this->assertStringNotContainsString($word, $text, "{$command}/{$status} completion says «{$word}»");
                }
            }
        }
    }

    private function assertNoRequesterIn(string $directory): void
    {
        foreach ((new Finder)->files()->in(base_path($directory))->name('*.php') as $file) {
            $this->assertStringNotContainsString('sender_telegram_id', $file->getContents(), $file->getRelativePathname().' reaches a requester');
            $this->assertStringNotContainsString('confirmation_telegram_message_id', $file->getContents(), $file->getRelativePathname().' threads onto a requester');
        }
    }
}
