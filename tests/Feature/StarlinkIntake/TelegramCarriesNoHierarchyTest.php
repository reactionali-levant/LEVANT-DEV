<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\TestCase;

/**
 * No classification, entity or distribution place reaches Telegram. Ever.
 *
 * Telegram is a third party. Every byte in a reply crosses their servers, sits
 * in their storage, and stays in the chat history of a phone this company does
 * not control. The owner's rule is that the hierarchy does not go there for
 * anybody — not a sender, not an operator, not an administrator. A rule about
 * the channel does not have exceptions for seniority.
 *
 * `AccountCardFormatter::NEVER_SENT` states the same rule for the lookup bot
 * and `ScopedLookupMatrixTest` enforces it there. This is the intake side.
 *
 * ## The two exceptions, and where they are not
 *
 * A Classification may set `telegram_show_entity_names`, which lets **its own
 * Entities** be drawn by name on the buttons somebody chooses a branch from,
 * and named once in that request's review. `ClassificationEntityNameDisplayTest`
 * owns that behaviour.
 *
 * An Operator choosing which of **their own Classifications** a New Activation
 * is for sees those Classifications' names on that question's buttons (owner,
 * 2026-10-21). `OperatorChoosesClassificationTest` owns that one.
 *
 * Nothing here moved. Neither exception covers Distribution Places, and both
 * are confined to a question somebody chooses from; every message below is one
 * nobody chooses anything from — a confirmation, an operator card, a
 * supervisor's approval request. Those still carry no hierarchy at all, for
 * anybody, which is why the sentinels stay.
 *
 * Every message is built from a submission whose hierarchy values are unique
 * sentinels, so a leak is a string match rather than a judgement about
 * formatting. The place **code** is deliberately not a sentinel: six characters
 * that resolve server-side are what replaced the names, and they are allowed.
 */
final class TelegramCarriesNoHierarchyTest extends TestCase
{
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    private const SENTINELS = ['CLASSIFICATIONLEAK', 'ENTITYLEAK', 'PLACELEAK'];

    /**
     * The Arabic field labels, so a leak is caught even with an empty value.
     * «الجهة الفرعية» is the current name of the Distribution Place label;
     * «مكان التوزيع» is the one it carried before, kept so neither returns.
     */
    private const LABELS = ['التصنيف:', 'الجهة:', 'الجهة الفرعية:', 'مكان التوزيع:'];

    private IntakeSubmission $submission;

    protected function setUp(): void
    {
        parent::setUp();

        $party = IntakeParty::create(['name' => 'CLASSIFICATIONLEAK']);

        $this->submission = IntakeSubmission::create([
            'reference' => 'SZMPEV3T',
            'command' => 'new_activation',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678',
            'holder_name' => 'Ahmad Ali',
            'device_type' => DeviceType::Standard->value,
            'sender_telegram_id' => '7584854472',
            'classification_id' => $this->classificationFor($party),
            'party_name_snapshot' => 'CLASSIFICATIONLEAK',
            'entity' => 'ENTITYLEAK',
            'distribution_place' => 'PLACELEAK',
            'priority' => 'normal',
            'status' => IntakeSubmission::STATUS_PENDING,
        ]);
    }

    public function test_the_sender_confirmation_carries_no_hierarchy(): void
    {
        $this->assertClean(app(IntakeMessageCatalog::class)->confirmation($this->submission));
    }

    public function test_the_operator_topic_card_carries_no_hierarchy(): void
    {
        // The operator is staff, and this is the message that used to name all
        // three. Staff is not an exception; the channel is the same.
        $this->assertClean(
            app(IntakeMessageCatalog::class)->submissionForTopic($this->submission, 'مرسل', '7584854472'),
        );
    }

    public function test_the_operator_card_carries_no_hierarchy(): void
    {
        $this->assertClean(app(IntakeMessageCatalog::class)->operatorCard($this->submission));
    }

    public function test_the_supervisor_approval_card_carries_no_hierarchy(): void
    {
        $this->assertClean(app(IntakeMessageCatalog::class)->approvalRequestCard($this->submission));
    }

    public function test_the_place_code_is_still_allowed(): void
    {
        /*
         * The control, and it is what keeps the rule usable.
         *
         * A test that only asserted absence would pass just as well if the
         * routing prompt had been deleted along with the names — and then a
         * sender could not file a request at all. The code is the mechanism
         * that replaced them, so it has to still be there.
         */
        $review = app(IntakeMessageCatalog::class)->reviewFor('new_activation', [
            'identifier_value' => 'M1HT12345678',
            'place_public_code' => 'K7M2QX',
        ]);

        $this->assertStringContainsString('K7M2QX', $review);
        $this->assertClean($review);
    }

    public function test_the_review_names_no_branch_without_the_classifications_permission(): void
    {
        /*
         * The review prints a branch name only when `entity_name_display` is
         * present, and `RoutesRequestDestination::patchFor()` sets that key
         * only for a Classification that opted in. A review assembled without
         * it — which is every other Classification, and every request type
         * other than a new activation — is what it always was.
         *
         * `entity` is deliberately supplied here and must not be printed: it is
         * the historical text column, written on every request for our own
         * screens, and a formatter reading it instead of the permission key
         * would name the branch for everybody.
         */
        $review = app(IntakeMessageCatalog::class)->reviewFor('new_activation', [
            'identifier_value' => 'M1HT12345678',
            'place_public_code' => 'K7M2QX',
            'entity' => 'ENTITYLEAK',
        ]);

        $this->assertClean($review);
    }

    /**
     * The control for the test above, and the boundary this file states:
     * without it, "no name in the review" would pass just as well on a
     * formatter that had lost the ability to print one at all, and the opt-in
     * would be dead code nobody noticed.
     *
     * ## What changed, and why the fixture grew
     *
     * This used to hand the catalog a bare `entity_name_display` string and
     * assert it came back. That made the wizard's own snapshot the PERMISSION:
     * the key is written at routing time if the flag was on THEN, so a
     * Classification whose setting was revoked while a sender was halfway
     * through the wizard still had its branch named on the review, and the
     * person revoking it had no way to know.
     *
     * The flag is a current presentation policy, so the review now resolves the
     * live Entity from `entity_id` and asks `EntityTelegramNamePolicy`. The
     * fixture therefore needs a real branch — which is the point, not overhead:
     * the second half below is the assertion the old shape could not make.
     *
     * The place and the classification are still absent, with no flag.
     */
    public function test_the_review_names_the_branch_when_the_classification_allows_it(): void
    {
        /*
         * Reused, not created: `IntakeParty::create()` in setUp already made
         * the Classification of this name. Keeping the sentinel name is the
         * point — the assertions below prove the CLASSIFICATION still does not
         * leak while its Entity is deliberately named.
         */
        $classification = Classification::query()->where('name', 'CLASSIFICATIONLEAK')->firstOrFail();
        $classification->forceFill(['telegram_show_entity_names' => true])->save();

        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'إدارة الإعلام'])->save();

        $attributes = [
            'identifier_value' => 'M1HT12345678',
            'place_public_code' => 'K7M2QX',
            'entity_id' => $entity->id,
            'entity_name_display' => 'إدارة الإعلام',
        ];

        $review = app(IntakeMessageCatalog::class)->reviewFor('new_activation', $attributes);

        $this->assertStringContainsString('إدارة الإعلام', $review);
        $this->assertStringContainsString('K7M2QX', $review);
        foreach (['CLASSIFICATIONLEAK', 'PLACELEAK'] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $review);
        }

        /*
         * Revoked mid-wizard. The snapshot is still in the bag and is still the
         * right NAME; it is no longer permission to print it.
         */
        $classification->forceFill(['telegram_show_entity_names' => false])->save();

        $this->assertStringNotContainsString(
            'إدارة الإعلام',
            app(IntakeMessageCatalog::class)->reviewFor('new_activation', $attributes),
            'a wizard-time snapshot outlived the setting that permitted it',
        );
    }

    private function assertClean(string $message): void
    {
        foreach (self::SENTINELS as $sentinel) {
            $this->assertStringNotContainsString(
                $sentinel,
                $message,
                "[{$sentinel}] reached a Telegram message",
            );
        }

        /*
         * Matched at the start of a line, which is the difference between a
         * name and a code.
         *
         * `رمز الجهة الفرعية: K7M2QX` contains `الجهة الفرعية:` as a substring
         * and is the one form that IS allowed — six characters the server
         * resolves, carrying no name. A bare substring check failed on it and
         * would have pushed the fix towards deleting the code line too.
         */
        foreach (self::LABELS as $label) {
            foreach (explode('
', $message) as $line) {
                $this->assertStringStartsNotWith(
                    $label,
                    ltrim($line),
                    "the label [{$label}] reached a Telegram message",
                );
            }
        }
    }
}
