<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\ProviderProduct;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\Plans\ConfigurationPriceService;
use App\Modules\Accounts\Services\Plans\PlanCatalogService;
use App\Modules\Accounts\Services\Plans\PlanConfigurationService;
use App\Modules\Accounts\Services\Plans\PlanPricingService;
use App\Modules\Accounts\Services\Plans\PlanProviderMappingService;
use App\Modules\Accounts\Services\Plans\ProviderProductClassificationService;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Auth\Services\TotpService;
use App\Platform\Auth\Services\TwoFactorService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The fixture the browser suite runs against.
 *
 * Deterministic on purpose, and every part of that word is doing work. A
 * screenshot suite compares one run against another, so anything that varies
 * between runs — a generated id in a label, a relative date, a random name —
 * becomes a diff that means nothing and trains people to accept diffs.
 *
 * So: fixed names, fixed account numbers, and enough rows that a table is a
 * table rather than one line.
 *
 * ## The credentials problem, and why this file writes a JSON handout
 *
 * Logging in needs a password *and* a TOTP code, and the browser suite cannot
 * invent either. The obvious shortcuts are both wrong: a test-only login route
 * is a bypass that would ship, and hard-coding the secret's storage format
 * would break the moment TwoFactorService changes how it stores one.
 *
 * Instead the real services enrol the user exactly as a human would, and the
 * secret they produce is written to a file the suite reads. No production code
 * learns that tests exist.
 *
 * Local only, and it refuses to run anywhere else — see `handoff()`.
 */
final class UiFixtureSeeder extends Seeder
{
    public const PASSWORD = 'UiFixture!99';

    public const EMAIL = 'ui-fixture@company.example';

    public const SUPERVISOR_EMAIL = 'ui-supervisor@company.example';

    public const PLANS_EMAIL = 'ui-plans@company.example';

    /** Where the suite collects the credentials. Git-ignored. */
    public const HANDOFF = 'storage/app/private/ui-fixture.json';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException(
                'UiFixtureSeeder creates a user with a known password and writes its 2FA '
                .'secret to disk. It exists for the browser suite and must never run outside local.',
            );
        }

        $user = $this->admin();
        $classification = $this->hierarchy();
        $supervisor = $this->supervisor($classification);

        /*
         * The fixture admin is also an operator, which is the owner's own
         * shape and the only one that shows the Requests view switcher: an
         * administrator alone has a single view, so the control that moves
         * between «الطلبات المسندة إليّ» and «مركز الطلبات» never rendered and
         * could not be tested. Additive, and it grants nothing an operator
         * assignment does not already grant.
         */
        $operator = new IntakeOperator;
        $operator->forceFill([
            'user_id' => $user->id,
            'telegram_id' => '7030303',
            'is_active' => true,
        ])->save();

        IntakeSubmission::query()->whereIn('reference', ['REQA1002', 'REQA1004'])
            ->update(['owner_operator_id' => $operator->id]);

        $plans = $this->plansManager();
        $this->plans($plans);

        $this->handoff($user, $supervisor, $plans);
    }

    /**
     * An administrator with two-factor already enrolled.
     *
     * Enrolled through `TwoFactorService` rather than by writing columns, so
     * this keeps working when the storage changes — and so the fixture is a
     * user the application itself considers legitimate rather than one assembled
     * behind its back.
     */
    private function admin(): User
    {
        $user = User::factory()->create([
            'email' => self::EMAIL,
            'name' => 'مشرف الواجهة',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
            'password' => self::PASSWORD,
        ]);

        $setup = app(TwoFactorService::class)->beginSetup($user);
        $secret = (string) $setup['secret'];

        // Confirm with a code generated from the secret we were just handed,
        // which is what an operator does with their phone.
        $confirmed = app(TwoFactorService::class)->confirmSetup(
            $user->fresh(),
            app(TotpService::class)->codeFor($secret),
        );

        if ($confirmed === null) {
            throw new RuntimeException('two-factor enrolment failed for the UI fixture user');
        }

        foreach ([
            PlatformPermissionService::ACCOUNTS_IMPORT,
            PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE,
        ] as $permission) {
            app(PlatformPermissionService::class)->bootstrapGrant(
                $user->fresh(), $permission, new GrantExplicitPermissionCommand,
            );
        }

        $this->secret = $secret;

        return $user->fresh();
    }

    private string $secret = '';

    private string $supervisorSecret = '';

    private string $plansSecret = '';

    /**
     * A hierarchy and enough accounts to fill a table.
     *
     * Twelve rows rather than three: a table with three rows never shows the
     * density, alignment or wrapping problems the suite exists to catch.
     */
    private function hierarchy(): Classification
    {
        $classification = Classification::create(['name' => 'شركة الشام']);

        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'المدير محمد'])->save();

        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();

        $this->branches($classification);

        app(DistributionPlacePublicCodeService::class)->backfill(true);

        // Statuses spread across the rows so every badge style appears at least
        // once — a screenshot of twelve identical rows proves one style works.
        $states = [
            AllocationStatus::Available,
            AllocationStatus::Disabled,
            AllocationStatus::Activated,
            AllocationStatus::Reserved,
        ];

        foreach (range(1, 12) as $index) {
            $account = new StarlinkAccount;
            $account->forceFill([
                'account_number' => sprintf('ST-%04d', 7000 + $index),
                'account_name' => 'حساب رقم '.$index,
                'device_type' => 'standard',
                'classification_id' => $classification->id,
                'entity_id' => $entity->id,
                'distribution_place_id' => $place->id,
                'serial_number' => sprintf('SER-%05d', $index),
                'allocation_status' => AllocationStatus::Disabled->value,
                'allocation_order' => $index,
                'availability_status' => 'available',
                'is_active' => true,
                'origin' => 'ui_fixture',
            ])->save();

            // Set after insert: `available` is only legal once the row carries
            // the classification, device type and order the CHECK insists on.
            $account->forceFill(['allocation_status' => $states[$index % 4]->value])->save();
        }

        $this->senders($classification, $entity);
        $this->requests($classification);

        return $classification;
    }

    /**
     * Requests and a supervisor identity, so those two tables have rows.
     *
     * Both pages rendered an empty state in the fixture, which meant the suite
     * could photograph and measure the Senders table and neither of the other
     * two — and an empty table is exactly the shape that hides a table defect.
     * The Request Center's admin view reads every submission regardless of who
     * filed it, so unowned rows are enough to render the table honestly.
     *
     * Statuses and types are spread so every badge tone appears at least once:
     * a column of six identical badges proves one tone works.
     */
    private function requests(Classification $classification): void
    {
        $rows = [
            ['REQA1001', 'new_activation', IntakeSubmission::STATUS_PENDING, 'ut01234567-89abcdef-01234567'],
            ['REQA1002', 'fault', IntakeSubmission::STATUS_DONE, 'M40001'],
            ['REQA1003', 'password_change', IntakeSubmission::STATUS_NOT_DONE, 'M40002'],
            ['REQA1004', 'device_stop', IntakeSubmission::STATUS_PENDING, '4000123'],
            ['REQA1005', 'stopped_device_reactivation', IntakeSubmission::STATUS_DONE, '4000124'],
        ];

        foreach ($rows as [$reference, $command, $status, $identifier]) {
            $submission = new IntakeSubmission;
            $submission->forceFill([
                'reference' => $reference,
                'command' => $command,
                'identifier_type' => str_starts_with($identifier, 'ut') ? 'ut' : 'serial',
                'identifier_value' => $identifier,
                'sender_telegram_id' => '7010101',
                'sender_label' => 'مرسل مربوط',
                'status' => $status,
                'classification_id' => $classification->id,
            ])->save();
        }

        // Two, and one of them stopped: one row cannot show a row separator —
        // the last row deliberately has none — and one state cannot show that
        // the status badge has more than one tone.
        foreach ([['مشرف الشام', '7020202', true], ['مشرف حلب', '7020203', false]] as [$name, $telegramId, $active]) {
            $supervisor = new IntakePartySupervisor;
            $supervisor->forceFill([
                'classification_id' => $classification->id,
                'name' => $name,
                'telegram_id' => $telegramId,
                'is_active' => $active,
            ])->save();
        }
    }

    /**
     * More branches than fit on a screen.
     *
     * One Entity was enough to render a page and not enough to test one: every
     * dropdown in the fixture held at most seven rows, so no list in the suite
     * ever scrolled, and the two defects that only appear in a scrolling list
     * — a drag being read as a choice, and a picker growing the page without
     * limit — passed cleanly on a fixture that could not express them.
     *
     * Deliberately account-free and sender-free: these exist to give the
     * hierarchy pickers something to overflow with, and attaching rows to them
     * would move the numbers every table test reads.
     */
    private function branches(Classification $classification): void
    {
        $names = [
            'مديرية التربية', 'مديرية الصحة', 'مديرية الزراعة', 'مديرية النقل',
            'مديرية الكهرباء', 'مديرية المياه', 'مديرية الأشغال', 'مديرية الثقافة',
            'مديرية الشباب', 'مديرية السياحة', 'مديرية الصناعة', 'مديرية التجارة',
            'مديرية الأوقاف', 'مديرية العمل', 'مديرية الإعلام', 'مديرية البيئة',
            'مديرية الاتصالات',
        ];

        foreach ($names as $index => $name) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

            $place = new DistributionPlace;
            $place->forceFill(['entity_id' => $entity->id, 'name' => 'نقطة '.($index + 1)])->save();
        }
    }

    /**
     * Two senders, so the senders table has rows to measure.
     *
     * Added because the density tests — "a row is not taller than its data",
     * "a row shows at most one action beside its menu" — skipped on an empty
     * table and reported a pass. That table is the exact screen where three
     * 44px buttons in one cell turned the row into a toolbar, so a suite that
     * cannot see it is a suite that cannot catch the thing it was written for.
     *
     * One linked and one not, because the two render different cells: a linked
     * sender shows a state badge and carries an unlink action in its menu, an
     * unlinked one shows an input and its Link button.
     */
    private function senders(Classification $classification, Entity $entity): void
    {
        $linkedUser = User::factory()->create([
            'email' => 'ui-sender@company.example',
            'name' => 'مرسل مربوط',
        ]);
        $linkedUser->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => '7010101',
        ])->save();

        $linked = IntakeSender::create([
            'classification_id' => $classification->id,
            'label' => 'مرسل مربوط',
            'telegram_id' => '7010101',
            'is_active' => true,
        ]);
        $linked->forceFill(['user_id' => $linkedUser->id, 'entity_id' => $entity->id])->save();

        // An allow-list line with no platform user behind it: the other half of
        // the table, and the row whose actions cell differs.
        IntakeSender::create([
            'classification_id' => $classification->id,
            'label' => 'مرسل من القائمة القديمة',
            'telegram_id' => '7020202',
            'is_active' => true,
        ]);
    }

    /**
     * A classification supervisor, scoped to one branch.
     *
     * Added because the browser suite signed in as an administrator and nothing
     * else, so every screen a scoped role sees went untested — and three
     * separate defects reached the owner that way: a crash on the accounts
     * table, a white page on the hierarchy, and filters for columns the role is
     * not shown. All three were only reachable as this user.
     *
     * The grant is what makes the role real. Without one the scope resolves to
     * nothing and the workspace falls back to the minimal menu, so the pages
     * under test are never rendered at all — a fixture that would have passed
     * while proving nothing.
     */
    private function supervisor(Classification $classification): User
    {
        $user = User::factory()->create([
            'email' => self::SUPERVISOR_EMAIL,
            'name' => 'مشرف التصنيف',
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'is_admin' => false,
            'password' => self::PASSWORD,
        ]);

        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $classification->id,
            'granted_at' => now(),
        ])->save();

        $setup = app(TwoFactorService::class)->beginSetup($user);
        $secret = (string) $setup['secret'];

        if (app(TwoFactorService::class)->confirmSetup($user->fresh(), app(TotpService::class)->codeFor($secret)) === null) {
            throw new RuntimeException('two-factor enrolment failed for the supervisor fixture');
        }

        $this->supervisorSecret = $secret;

        return $user->fresh();
    }

    /**
     * A third administrator, the only one who manages the plan catalog.
     *
     * `starlink-plans.manage` is explicit-only, and granting it to the main
     * fixture admin would add «إدارة الباقات» to the sidebar of every page the
     * layout baselines photograph — a diff in four images that says nothing
     * about those pages. A separate person keeps them as they were.
     */
    private function plansManager(): User
    {
        $user = User::factory()->create([
            'email' => self::PLANS_EMAIL,
            'name' => 'مدير الباقات',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
            'password' => self::PASSWORD,
        ]);

        $setup = app(TwoFactorService::class)->beginSetup($user);
        $secret = (string) $setup['secret'];
        if (app(TwoFactorService::class)->confirmSetup($user->fresh(), app(TotpService::class)->codeFor($secret)) === null) {
            throw new RuntimeException('two-factor enrolment failed for the plans fixture');
        }
        app(PlatformPermissionService::class)->bootstrapGrant(
            $user->fresh(), PlatformPermissionService::PLANS_MANAGE, new GrantExplicitPermissionCommand,
        );
        $this->plansSecret = $secret;

        return $user->fresh();
    }

    /**
     * A catalog with every shape the plans page draws.
     *
     * Two fixed plans, a data-block plan on each pricing method (one priced by
     * components with one fixed override, one by fixed final prices with a
     * configuration left unpriced), and two archived plans — in every status, so
     * each badge and each lifecycle action renders. The provider products
     * include Starlink's own long ids, an unclassified capture and a top-up,
     * because a long id in a narrow column is exactly what overflowed.
     *
     * Built through the catalog services, as an administrator would, so the
     * fixture can only hold what the server accepts. Every price is an
     * invented LEVANT selling price for the screenshots; the Starlink
     * reference prices are invented too, and deliberately different.
     */
    private function plans(User $actor): void
    {
        $products = [];
        foreach ([
            ['cy-consumer-subscription-roam-100-0526', 'CY', ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 100, false, 5000],
            ['cy-consumer-subscription-mini-mobile-regional-increased-0526', 'CY', ProviderProduct::TYPE_SUBSCRIPTION_PLAN, null, true, 16500],
            ['cy-consumer-local-priority-terminal-access-fee', 'CY', ProviderProduct::TYPE_DATA_BLOCK_BASE, null, false, 6500],
            ['cy-consumer-local-priority-50gb-data-block', 'CY', ProviderProduct::TYPE_DATA_BLOCK, null, false, 1000],
            ['cy-consumer-local-priority-500gb-data-block', 'CY', ProviderProduct::TYPE_DATA_BLOCK, null, false, 9000],
            ['cy-consumer-local-priority-50gb-data-topup', 'CY', ProviderProduct::TYPE_DATA_TOP_UP, null, false, 1500],
            ['cy-consumer-global-priority-terminal-access-fee', 'CY', ProviderProduct::TYPE_DATA_BLOCK_BASE, null, false, 9500],
            ['cy-consumer-global-priority-50gb-data-block', 'CY', ProviderProduct::TYPE_DATA_BLOCK, null, false, 2000],
            ['cy-consumer-global-priority-500gb-data-block', 'CY', ProviderProduct::TYPE_DATA_BLOCK, null, false, 18000],
            ['gr-consumer-subscription-roam-unlimited-maritime-extended-coverage-0627', 'GR', ProviderProduct::TYPE_UNKNOWN, null, false, 25000],
            ['cy-consumer-subscription-roam-50-trial-0326', 'CY', ProviderProduct::TYPE_UNKNOWN, null, false, 3000],
        ] as [$productId, $region, $type, $allowance, $unlimited, $reference]) {
            $products[$productId] = ProviderProduct::create([
                'product_id' => $productId, 'region_code' => $region, 'currency' => 'USD',
                'product_type' => $type, 'is_standby' => false,
                'data_allowance_gb' => $allowance, 'is_unlimited' => $unlimited,
                'reference_price_minor' => $reference, 'minor_unit_exponent' => 2,
                'last_seen_at' => '2026-10-30 09:15:00',
            ]);
        }

        $catalog = app(PlanCatalogService::class);
        $pricing = app(PlanPricingService::class);
        $mappings = app(PlanProviderMappingService::class);
        $configurations = app(PlanConfigurationService::class);
        $blockPrices = app(ConfigurationPriceService::class);
        $since = Carbon::parse('2026-10-01 00:00:00');

        $fixed = static fn (string $key, string $name, ?int $gb, bool $unlimited, int $order, ?string $description = null): array => [
            'key' => $key, 'name_ar' => $name, 'description' => $description, 'data_allowance_gb' => $gb,
            'is_unlimited' => $unlimited, 'visible_in_new_activation' => true, 'visible_in_plan_change' => true,
            'plan_change_immediate_enabled' => true, 'plan_change_next_cycle_enabled' => false, 'sort_order' => $order,
        ];

        $hundred = $catalog->createPlan($actor, $fixed('roam-100', 'باقة 100 GB', 100, false, 10));
        $pricing->addPriceVersion($actor, $hundred, ['currency' => 'USD', 'sell_price' => '60.00', 'cost' => '50.00', 'effective_from' => Carbon::parse('2026-09-01')]);
        $pricing->addPriceVersion($actor, $hundred, ['currency' => 'USD', 'sell_price' => '65.00', 'cost' => '50.00', 'effective_from' => $since]);
        $mappings->addMapping($actor, $hundred, $products['cy-consumer-subscription-roam-100-0526'], ['direction' => 'both']);
        $catalog->activate($actor, $hundred);

        $unlimited = $catalog->createPlan($actor, $fixed('unlimited', 'الباقة المفتوحة', null, true, 20, 'إنترنت غير محدود على الخط الإقليمي.'));
        $pricing->addPriceVersion($actor, $unlimited, ['currency' => 'USD', 'sell_price' => '130.00', 'effective_from' => $since]);
        $mappings->addMapping($actor, $unlimited, $products['cy-consumer-subscription-mini-mobile-regional-increased-0526'], ['direction' => 'plan_change']);
        $catalog->activate($actor, $unlimited);

        $blocks = static fn (string $key, string $name, string $method, int $order, string $description): array => [
            'key' => $key, 'name_ar' => $name, 'description' => $description, 'configuration_kind' => CommercialPlan::KIND_DATA_BLOCKS,
            'pricing_method' => $method, 'min_total_blocks' => 1, 'visible_in_new_activation' => true,
            'visible_in_plan_change' => false, 'plan_change_immediate_enabled' => false, 'plan_change_next_cycle_enabled' => true,
            'sort_order' => $order,
        ];

        $local = $catalog->createPlan($actor, $blocks('local-priority', 'أولوية محلية بحزم بيانات', CommercialPlan::PRICING_COMPONENT, 30,
            'اشتراك أولوية محلية يُباع بحزم 50 GB و500 GB. السعر = الاشتراك الأساسي + سعر كل حزمة.'));
        $mappings->addMapping($actor, $local, $products['cy-consumer-local-priority-terminal-access-fee'], ['direction' => 'both']);
        $pricing->addPriceVersion($actor, $local, ['currency' => 'USD', 'sell_price' => '40.00', 'effective_from' => $since]);
        foreach ([[50, 0, 10, '12.00'], [500, 0, 2, '95.00']] as [$size, $min, $max, $unit]) {
            $configurations->setBlockRule($actor, $local, [
                'block_size_gb' => $size, 'min_quantity' => $min, 'max_quantity' => $max,
                'provider_product_id' => $products["cy-consumer-local-priority-{$size}gb-data-block"]->id,
            ]);
            $blockPrices->addBlockPriceVersion($actor, $local, ['block_size_gb' => $size, 'currency' => 'USD', 'unit_sell_price' => $unit, 'effective_from' => $since]);
        }
        foreach ([[50 => 1], [50 => 2], [500 => 1], [50 => 1, 500 => 1]] as $order => $quantities) {
            $configuration = $configurations->createConfiguration($actor, $local, $quantities, $order);
            if ($order < 2) {
                $configurations->updateConfiguration($actor, $configuration, ['published_new_activation' => true]);
            }
            if ($order === 2) {
                // The override: this one sells at its own final price, not the formula.
                $blockPrices->addConfigurationPriceVersion($actor, $configuration, ['currency' => 'USD', 'sell_price' => '125.00', 'effective_from' => $since]);
            }
        }

        $global = $catalog->createPlan($actor, $blocks('global-priority-fixed', 'أولوية عالمية للمناطق البرية والبحرية — سعر نهائي لكل تهيئة', CommercialPlan::PRICING_FIXED, 40,
            'كل تهيئة تُباع بسعرها النهائي الذي تُدخله الإدارة، ولا يُضاف إليه سعر أساسي.'));
        $mappings->addMapping($actor, $global, $products['cy-consumer-global-priority-terminal-access-fee'], ['direction' => 'new_activation', 'account_constraint' => 'ACC-2049-LEVANT-PRIORITY']);
        foreach ([[50, 1, 4], [500, 0, 1]] as [$size, $min, $max]) {
            $configurations->setBlockRule($actor, $global, [
                'block_size_gb' => $size, 'min_quantity' => $min, 'max_quantity' => $max,
                'provider_product_id' => $products["cy-consumer-global-priority-{$size}gb-data-block"]->id,
            ]);
        }
        $priced = $configurations->createConfiguration($actor, $global, [50 => 1], 0);
        $blockPrices->addConfigurationPriceVersion($actor, $priced, ['currency' => 'USD', 'sell_price' => '75.00', 'effective_from' => $since]);
        $configurations->createConfiguration($actor, $global, [50 => 2, 500 => 1], 1);
        $catalog->activate($actor, $global);
        $catalog->disable($actor, $global);

        // Archived plans with something on every tab — a price, a mapping, a
        // rule, a block price, a priced and published configuration — so the
        // read-only spec proves the page offers no write on any of them,
        // rather than passing on tabs that were empty anyway.
        $archived = $catalog->createPlan($actor, $fixed('trial-50-archived', 'باقة تجريبية 50 GB', 50, false, 90,
            'باقة قديمة استُخدمت للتجربة. بقيت أسعارها وسجلاتها محفوظة بعد الأرشفة، ولا تظهر في أي طلب.'));
        $pricing->addPriceVersion($actor, $archived, ['currency' => 'USD', 'sell_price' => '35.00', 'effective_from' => Carbon::parse('2026-08-01')]);
        $trialSku = app(ProviderProductClassificationService::class)
            ->classify($actor, $products['cy-consumer-subscription-roam-50-trial-0326'], ProviderProduct::TYPE_SUBSCRIPTION_PLAN, 50, false);
        $mappings->addMapping($actor, $archived, $trialSku, ['direction' => 'both']);
        $catalog->archive($actor, $archived);

        $pilot = $catalog->createPlan($actor, $blocks('priority-pilot-archived', 'أولوية تجريبية مؤرشفة', CommercialPlan::PRICING_COMPONENT, 95,
            'تجربة سابقة لباقة حزم، أُرشفت بعد انتهائها.'));
        $pricing->addPriceVersion($actor, $pilot, ['currency' => 'USD', 'sell_price' => '30.00', 'effective_from' => $since]);
        $configurations->setBlockRule($actor, $pilot, ['block_size_gb' => 50, 'min_quantity' => 0, 'max_quantity' => 4, 'provider_product_id' => null]);
        $blockPrices->addBlockPriceVersion($actor, $pilot, ['block_size_gb' => 50, 'currency' => 'USD', 'unit_sell_price' => '10.00', 'effective_from' => $since]);
        $trial = $configurations->createConfiguration($actor, $pilot, [50 => 1], 0);
        $configurations->updateConfiguration($actor, $trial, ['published_new_activation' => true]);
        $blockPrices->addConfigurationPriceVersion($actor, $trial, ['currency' => 'USD', 'sell_price' => '39.00', 'effective_from' => $since]);
        $catalog->archive($actor, $pilot);
    }

    /**
     * Hand the credentials to the suite.
     *
     * A file rather than console output, because the suite reads it
     * programmatically and parsing a seeder's prose is a way to break on a
     * wording change.
     */
    private function handoff(User $user, User $supervisor, User $plans): void
    {
        $path = base_path(self::HANDOFF);
        File::ensureDirectoryExists(dirname($path));

        File::put($path, json_encode([
            'email' => $user->email,
            'password' => self::PASSWORD,
            'totp_secret' => $this->secret,
            // The second account, so a test can ask what a scoped role sees
            // without a second seeder run.
            'supervisor' => [
                'email' => $supervisor->email,
                'password' => self::PASSWORD,
                'totp_secret' => $this->supervisorSecret,
            ],
            'plans' => [
                'email' => $plans->email,
                'password' => self::PASSWORD,
                'totp_secret' => $this->plansSecret,
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->command?->info("UI fixture ready. Credentials written to {$path}");
    }
}
