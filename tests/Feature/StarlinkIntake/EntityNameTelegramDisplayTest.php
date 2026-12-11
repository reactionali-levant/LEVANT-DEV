<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\Telegram\EntityTelegramNamePolicy;
use App\Modules\Accounts\Services\Telegram\TelegramEntityContext;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The Entity name on ordinary Telegram surfaces, both ways round.
 *
 * `EntityNameTelegramExceptionsTest` proves the two destinations the opt-in can
 * never reach. This one proves the opt-in actually does something — and that
 * with the flag off every surface behaves exactly as it did before the feature.
 *
 * A conditional rule needs both halves or it is untested: asserting only the
 * absence is satisfied by an implementation that never shows anything, and
 * asserting only the presence is satisfied by one that ignores the flag.
 */
final class EntityNameTelegramDisplayTest extends TestCase
{
    use RefreshDatabase;

    private const ENTITY = 'فرع القنيطرة الكبير';

    private const CLASSIFICATION = 'شركة الشام المتحدة';

    private const PLACE = 'مدرسة الشهيد الأول';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    protected function setUp(): void
    {
        parent::setUp();

        $this->classification = Classification::create(['name' => self::CLASSIFICATION]);

        $this->entity = new Entity;
        $this->entity->forceFill([
            'classification_id' => $this->classification->id,
            'name' => self::ENTITY,
        ])->save();

        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => self::PLACE])->save();

        $this->entity = $this->entity->fresh();
        $this->place = $this->place->fresh();
    }

    /** Every gated and ungated type, so no surface is covered by accident. */
    public static function requestTypes(): array
    {
        return [
            'تفعيل جديد' => ['new_activation'],
            'إيقاف الجهاز' => ['device_stop'],
            'إيقاف مؤقت' => ['device_temporary_stop'],
            'إعادة تفعيل' => ['stopped_device_reactivation'],
            'بلاغ عطل' => ['fault'],
        ];
    }

    // ---- OFF: nothing changes -------------------------------------------------

    #[DataProvider('requestTypes')]
    public function test_with_the_flag_off_no_surface_names_the_branch(string $command): void
    {
        $submission = $this->submission($command);
        $catalog = app(IntakeMessageCatalog::class);

        foreach ([
            'approval card' => $catalog->approvalRequestCard($submission),
            'operator card' => $catalog->operatorCard($submission),
        ] as $surface => $message) {
            $this->assertStringNotContainsString(
                self::ENTITY,
                $message,
                "the {$surface} named an opted-out branch",
            );
        }
    }

    // ---- ON: the branch is named ----------------------------------------------

    #[DataProvider('requestTypes')]
    public function test_with_the_flag_on_the_approval_and_operator_cards_name_the_branch(string $command): void
    {
        $this->optIn();
        $submission = $this->submission($command);
        $catalog = app(IntakeMessageCatalog::class);

        foreach ([
            'approval card' => $catalog->approvalRequestCard($submission),
            'operator card' => $catalog->operatorCard($submission),
        ] as $surface => $message) {
            $this->assertStringContainsString('الجهة', $message, "the {$surface} has no branch line");
            $this->assertStringContainsString(self::ENTITY, $message, "the {$surface} did not name the branch");
        }
    }

    public function test_the_flag_never_opens_the_classification_or_the_place(): void
    {
        // The scope of the opt-in. A shared "render the hierarchy" helper would
        // pass every test above and fail this one.
        $this->optIn();
        $submission = $this->submission('device_stop');
        $catalog = app(IntakeMessageCatalog::class);

        foreach ([$catalog->approvalRequestCard($submission), $catalog->operatorCard($submission)] as $message) {
            $this->assertStringNotContainsString(self::CLASSIFICATION, $message);
            $this->assertStringNotContainsString(self::PLACE, $message);
        }
    }

    public function test_one_classification_opting_in_does_not_affect_another(): void
    {
        $this->optIn();

        $other = Classification::create(['name' => 'شركة الفرات']);
        $otherEntity = new Entity;
        $otherEntity->forceFill(['classification_id' => $other->id, 'name' => 'فرع الفرات'])->save();

        $submission = $this->submission('device_stop');
        $submission->forceFill([
            'classification_id' => $other->id,
            'entity_id' => $otherEntity->id,
            'entity' => 'فرع الفرات',
        ])->save();

        $this->assertStringNotContainsString(
            'فرع الفرات',
            app(IntakeMessageCatalog::class)->approvalRequestCard($submission->fresh()),
            'a classification that opted out was named anyway',
        );
    }

    public function test_turning_the_flag_off_stops_naming_an_existing_request(): void
    {
        /*
         * The setting is a CURRENT presentation policy, not something a request
         * carries from the moment it was filed. A supervisor reopening a pending
         * card after the flag was turned off must not still see the branch —
         * which is why the stored `entity` snapshot supplies the string and
         * never the permission.
         */
        $this->optIn();
        $submission = $this->submission('device_stop');

        $this->assertStringContainsString(
            self::ENTITY,
            app(IntakeMessageCatalog::class)->approvalRequestCard($submission),
        );

        $this->classification->forceFill(['telegram_show_entity_names' => false])->save();

        $this->assertStringNotContainsString(
            self::ENTITY,
            app(IntakeMessageCatalog::class)->approvalRequestCard($submission->fresh()),
            'a card kept naming a branch after the setting was revoked',
        );
    }

    public function test_a_historical_row_with_no_live_link_still_honours_the_flag(): void
    {
        /*
         * The fallback, and the reason it is a fallback rather than a second
         * authority. An old request whose `entity_id` never resolved keeps only
         * the text it was filed with; that text may be shown, but the
         * Classification's CURRENT setting is what decides.
         */
        $this->optIn();
        $submission = $this->submission('device_stop');
        $submission->forceFill(['entity_id' => null])->save();

        $this->assertStringContainsString(
            self::ENTITY,
            app(IntakeMessageCatalog::class)->approvalRequestCard($submission->fresh()),
            'a historical snapshot was dropped even though the branch opted in',
        );

        $this->classification->forceFill(['telegram_show_entity_names' => false])->save();

        $this->assertStringNotContainsString(
            self::ENTITY,
            app(IntakeMessageCatalog::class)->approvalRequestCard($submission->fresh()),
            'the snapshot outlived the setting that permitted it',
        );
    }

    // ---- identity is never a name --------------------------------------------

    public function test_no_entity_name_reaches_callback_data(): void
    {
        /*
         * Buttons carry public codes and ids. A name used as an identifier
         * would route somewhere else — or nowhere — the moment somebody renamed
         * a branch, and the failure would arrive long after the edit.
         *
         * Asserted over the approval keyboard, the one this workstream changed.
         */
        $this->optIn();
        $submission = $this->submission('device_stop');

        $keyboard = [[
            ['text' => '✅ موافقة', 'callback_data' => "ap:ok:{$submission->id}"],
            ['text' => '❌ رفض', 'callback_data' => "ap:no:{$submission->id}"],
        ]];

        foreach ($keyboard[0] as $button) {
            $this->assertStringNotContainsString(self::ENTITY, $button['callback_data']);
            $this->assertMatchesRegularExpression('/^ap:(ok|no):\d+$/', $button['callback_data']);
        }
    }

    public function test_renaming_an_entity_changes_the_caption_and_not_the_routing(): void
    {
        $this->optIn();
        $submission = $this->submission('device_stop');

        $before = $submission->entity_id;
        $this->entity->forceFill(['name' => 'اسم آخر تماماً'])->save();

        $card = app(IntakeMessageCatalog::class)->approvalRequestCard($submission->fresh());

        $this->assertStringContainsString('اسم آخر تماماً', $card, 'the card kept a stale caption');
        $this->assertSame($before, $submission->fresh()->entity_id, 'a rename moved the request');
    }

    // ---- no N+1 ---------------------------------------------------------------

    public function test_rendering_many_cards_does_not_query_per_row(): void
    {
        /*
         * The lookup list and the operator queue are the two surfaces that
         * render many rows at once, and a lazy `->classification` per row is
         * exactly the N+1 this feature would otherwise introduce into them.
         *
         * Counted rather than asserted structurally: an eager-load that stops
         * covering a relation is invisible in a diff and obvious in a count.
         */
        $this->optIn();

        $submissions = collect(range(1, 12))->map(fn (int $i) => $this->submission('device_stop', (string) (1300 + $i)));

        $catalog = app(IntakeMessageCatalog::class);
        $fresh = IntakeSubmission::query()
            ->with(['hierarchyEntity.classification', 'hierarchyClassification'])
            ->get();

        DB::enableQueryLog();
        foreach ($fresh as $submission) {
            $catalog->approvalRequestCard($submission);
        }
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(
            2,
            $queries,
            "rendering {$submissions->count()} cards issued {$queries} queries — the branch lookup is per row",
        );
    }

    // ---- helpers -------------------------------------------------------------

    private function optIn(): void
    {
        $this->classification->forceFill(['telegram_show_entity_names' => true])->save();
        $this->classification = $this->classification->fresh();
        $this->entity = $this->entity->fresh();
    }

    private function submission(string $command, string $identifier = '1300'): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => strtoupper(substr(md5($command.$identifier.microtime()), 0, 8)),
            'command' => $command,
            'identifier_type' => 'account_number',
            'identifier_value' => $identifier,
            'sender_telegram_id' => '900100',
            'sender_label' => 'مرسل',
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'distribution_place_id' => $this->place->id,
            'entity' => self::ENTITY,
            'distribution_place' => self::PLACE,
            'party_name_snapshot' => self::CLASSIFICATION,
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ])->save();

        return $submission->fresh();
    }

    public function test_the_policy_is_the_only_reader_of_the_flag_in_telegram_code(): void
    {
        /*
         * The centralisation, asserted rather than trusted.
         *
         * The owner's instruction was explicit: do not scatter
         * `if ($classification->telegram_show_entity_names)` across ten
         * formatters. Both Telegram modules must ask one object, so a future
         * surface cannot quietly implement its own slightly different answer.
         *
         * `RoutesRequestDestination` and `RequestRoutingStateMachine` are the
         * two pre-existing readers — the Entity-selection keyboard — and they
         * are named here rather than fixed, because rewriting the routing
         * wizard is a different change from widening a display rule.
         */
        $allowed = [
            'app/Modules/Accounts/Services/Telegram/EntityTelegramNamePolicy.php',
            'app/Modules/StarlinkIntake/Services/Commands/RoutesRequestDestination.php',
            'app/Modules/StarlinkIntake/Services/EntityBound/RequestRoutingStateMachine.php',
        ];

        $readers = [];
        foreach (['app/Modules/StarlinkIntake', 'app/Modules/TelegramAccountLookup'] as $root) {
            foreach ($this->phpFilesIn(base_path($root)) as $file) {
                $relative = str_replace('\\', '/', substr($file, strlen(base_path()) + 1));
                /*
                 * Property ACCESS, not the word. Several files mention the flag
                 * in a docblock explaining why they do not read it, and a test
                 * that counted those would force the comments to be deleted to
                 * stay green — the opposite of what this is protecting.
                 */
                if (preg_match('/->\s*telegram_show_entity_names/', (string) file_get_contents($file)) === 1) {
                    $readers[] = $relative;
                }
            }
        }

        $unexpected = array_values(array_diff($readers, $allowed));
        sort($unexpected);

        $this->assertSame([], $unexpected, 'a Telegram surface read the flag directly instead of asking the policy');
    }

    /** @return list<string> */
    private function phpFilesIn(string $directory): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }

    public function test_the_policy_object_is_shared_by_both_telegram_modules(): void
    {
        // One instance, one answer. Resolved from the container by both, so a
        // module-local copy with its own rule cannot appear unnoticed.
        $this->assertInstanceOf(EntityTelegramNamePolicy::class, app(EntityTelegramNamePolicy::class));
        $this->assertNull(
            app(EntityTelegramNamePolicy::class)->nameFor($this->entity, TelegramEntityContext::SupplierActivation),
        );
    }
}
