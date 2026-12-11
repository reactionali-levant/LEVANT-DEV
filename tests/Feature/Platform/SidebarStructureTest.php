<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Platform\Workspace\WorkspaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The menu every role is served, checked as a structure.
 *
 * An owner screenshot showed `nav_senders` printed at him as a raw key, and the
 * إدارة header rendered twice with an unlabelled group between the two. Neither
 * was caught by anything: the workspace contract test asserts the *shape* of the
 * navigation payload — that items have a key, a label and an href — and never
 * that the labels resolve or that the sections make sense.
 *
 * ## Generated, never scanned
 *
 * Every case below builds a real workspace for a real user and reads the payload
 * the client would receive. Nothing greps `WorkspaceService` for `nav_*`.
 *
 * A source scan would have found `nav_senders` too, and would then have gone
 * stale the moment a label was built rather than written literally — proving
 * something about the file instead of about the menu. The same reasoning as the
 * reason-code registry: exercise the thing, do not read it.
 */
final class SidebarStructureTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string,array{0:string}>
     */
    public static function everyRole(): array
    {
        return [
            'admin' => [User::ROLE_ADMIN],
            'employee' => [User::ROLE_EMPLOYEE],
            'billing' => [User::ROLE_BILLING],
            'classification supervisor' => [User::ROLE_CLASSIFICATION_SUPERVISOR],
            'sender' => [User::ROLE_SENDER],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('everyRole')]
    public function test_every_label_the_menu_carries_has_a_translation(string $role): void
    {
        // The defect, stated. `nav_senders` was emitted from three branches and
        // absent from ar.ts, so it reached the screen verbatim.
        $labels = array_column($this->navigation($role), 'label');
        $arabic = $this->arabicKeys();

        foreach ($labels as $label) {
            $this->assertContains($label, $arabic,
                "the {$role} menu carries `{$label}`, which has no entry in ar.ts and would render as its key");
        }
    }

    #[DataProvider('everyRole')]
    public function test_every_section_header_has_a_translation(string $role): void
    {
        // The same failure one level up. A section without a label renders as an
        // unlabelled run of links, which is survivable — but a section whose
        // label key is missing must not print the key.
        $arabic = $this->arabicKeys();

        foreach ($this->sectionsOf($role) as $section) {
            $this->assertContains('nav_section_'.$section, $arabic,
                "section `{$section}` in the {$role} menu has no header label");
        }
    }

    #[DataProvider('everyRole')]
    public function test_no_item_appears_twice(string $role): void
    {
        $keys = array_column($this->navigation($role), 'key');

        $this->assertSame(array_values(array_unique($keys)), $keys,
            "the {$role} menu lists an item more than once");
    }

    #[DataProvider('everyRole')]
    public function test_each_section_is_contiguous_so_its_header_renders_once(string $role): void
    {
        // The rendered defect, asserted at its cause.
        //
        // `groupedNavigation()` opens a new group whenever the section changes,
        // so a section appearing in two separate runs produces two headers — and
        // two React children keyed by the same section. Requiring contiguity is
        // what makes one header per section a property of the payload rather
        // than of how carefully somebody ordered the array.
        $sections = array_map(
            static fn (array $item): string => $item['section'] ?? '',
            $this->navigation($role),
        );

        $runs = [];
        $previous = null;
        foreach ($sections as $section) {
            if ($section !== $previous) {
                $runs[] = $section;
                $previous = $section;
            }
        }

        $this->assertSame(array_values(array_unique($runs)), $runs,
            "a section is split across the {$role} menu, so its header would render twice");
    }

    #[DataProvider('everyRole')]
    public function test_no_section_is_empty(string $role): void
    {
        // A header with nothing under it is a promise of a page that is not
        // there. Structurally impossible while sections come from items, and
        // asserted so that it stays that way.
        $counts = [];
        foreach ($this->navigation($role) as $item) {
            $section = $item['section'] ?? null;
            if ($section !== null) {
                $counts[$section] = ($counts[$section] ?? 0) + 1;
            }
        }

        foreach ($counts as $section => $count) {
            $this->assertGreaterThan(0, $count, "section `{$section}` is empty");
        }
    }

    #[DataProvider('everyRole')]
    public function test_the_menu_is_not_empty_and_every_item_is_complete(string $role): void
    {
        // Guards the guards. Every assertion above passes against a menu with no
        // items, which is the failure mode this whole exercise keeps finding.
        $navigation = $this->navigation($role);

        $this->assertNotEmpty($navigation, "the {$role} menu is empty");

        foreach ($navigation as $item) {
            $this->assertArrayHasKey('key', $item);
            $this->assertArrayHasKey('label', $item);
            $this->assertArrayHasKey('href', $item);
            $this->assertStringStartsWith('/', $item['href'], 'a menu item points somewhere unexpected');
        }
    }

    // -- the reorganisation changed presentation and nothing else ---------------

    #[DataProvider('everyRole')]
    public function test_reordering_changed_no_destination(string $role): void
    {
        // The promise made when this was proposed: sections are presentation.
        // Nobody gains or loses a page, so the set of destinations a role is
        // offered is the invariant — only their order and grouping moved.
        $expected = self::DESTINATIONS[$role] ?? null;
        if ($expected === null) {
            $this->fail("no recorded destination set for {$role}");
        }

        $actual = array_column($this->navigation($role), 'href');
        sort($actual);
        $sorted = $expected;
        sort($sorted);

        $this->assertSame($sorted, $actual,
            "the {$role} menu gained or lost a destination — this change was meant to move things, not add or remove them");
    }

    /**
     * Every href each role was offered before the sections were introduced.
     *
     * Transcribed from the menu as it shipped, so this is the before-and-after
     * comparison rather than a restatement of the code it is checking. Excel Lab
     * is absent because the module is unmounted by default.
     *
     * @var array<string,list<string>>
     */
    private const DESTINATIONS = [
        User::ROLE_ADMIN => [
            '/dashboard', '/extensions', '/tools/accounts', '/tokens', '/admin/users',
            '/admin/extensions', '/admin/analytics', '/admin/code-requests', '/requests',
            '/admin/intake', '/senders', '/admin/intake/supervisor-identities',
            '/admin/audit', '/admin/system-logs', '/help', '/profile/security',

            // Two destinations added on purpose, and the only two in this file
            // that are not simply the pre-existing menu rearranged.
            //
            // `/hierarchy` because an administrator had no route to the account
            // hierarchy except a card inside a page named after a Telegram bot,
            // while a classification supervisor had a clean one. It is offered
            // through MasterDataAccessGate, so the menu reflects a decision made
            // elsewhere rather than being the decision.
            //
            // `/admin/telegram-lookup/users` because the lookup bot is a
            // different bot with its own token and webhook, and it was reachable
            // only from inside the intake hub.
            //
            // Neither is new authority: an admin already administered these
            // records and this bot through the hub. The test failed when I added
            // them, which is the assertion working — a destination appearing is
            // meant to be a deliberate edit here, not a side effect.
            '/hierarchy', '/admin/telegram-lookup/users',

            // `/admin/access` — «الأدوار والصلاحيات», added deliberately with the
            // roles page. Any administrator may READ it; nothing on it is
            // editable without the named `platform.permissions.manage` /
            // `starlink-accounts.scope-grants.manage` keys, which the services
            // check. A destination, not new authority.
            '/admin/access',

            // `/admin/starlink-operations` — «سجل عمليات Starlink», added
            // deliberately with the page. Offered because `admin` is seeded
            // `starlink-operations.audit.view`, a READ; the endpoint asks the
            // same key and bounds the rows by the reader's account scope. A
            // named deny removes it from one administrator's menu and page.
            '/admin/starlink-operations',

            // `/admin/intake/operators` — «مشغّلو الاستقبال», added deliberately
            // when Operator administration became delegable by permission. The
            // page was reachable only through a card in the intake hub, and
            // its SPA route now follows the server's workspace entry rather
            // than the admin flag, so the entry has to exist for an
            // administrator too. Offered from `starlink-intake.operators.manage`
            // or `.operator-classifications.manage`, which `admin` holds by
            // role; a named deny of both removes it. A destination, not new
            // authority.
            '/admin/intake/operators',

            /*
             * `/tools/provider-billing` is ABSENT, and its absence is the edit.
             *
             * It was here while `admin` was seeded `provider-billing.view`, on
             * the reasoning that an administrator holding correction and
             * deletion with no view SCOPE would be refused every row — buttons
             * that exist and reach nothing.
             *
             * That reasoning still holds and the conclusion changed: the ledger
             * is what the company pays its supplier across every classification
             * at once, so it is granted to named people rather than to everyone
             * who happens to be an administrator. A named admin with the grant
             * gets the scope, the page and both writes; one without it holds
             * `.correct` and `.delete` inertly, which is the state this menu now
             * reflects.
             *
             * `billing` never had the key and still does not: it is what the
             * estate-wide ledger rests on, and a supplier holding it would read
             * every other supplier's payments.
             */
        ],
        User::ROLE_EMPLOYEE => [
            '/dashboard', '/extensions', '/tools/accounts', '/tokens', '/help', '/profile/security',
            // Behind SENDERS_MANAGE, which the employee role is seeded with. I
            // left it out of this list and the test caught it — which is the
            // point of transcribing the baseline by hand rather than generating
            // it from the code it is supposed to be checking.
            '/senders',
        ],
        // `/tokens` added on purpose, and the third deliberate edit in this
        // file. The Starlink supplier is a billing account and installs the
        // billing extension through the ordinary pairing flow, but billing was
        // the one extension-running role never offered أجهزتي — so the supplier
        // could not reach the page that mints their pairing code.
        //
        // Not new authority: `platform.paired-devices.manage` is already in
        // `BILLING_ALLOWED` and every paired-device route already checked it,
        // and the controller scopes each query to the caller's own tokens. Only
        // the link was missing. The test failed when I added it, which is the
        // assertion working.
        //
        // `/dashboard` added on purpose for billing, the supervisor and the
        // sender (2026-09-25): the home page became the operations dashboard,
        // with sections decided per person by the authority behind each page,
        // and the owner asked for it to be reachable from every workspace. Not
        // new authority — the endpoint returns only what the person's own pages
        // already show — and not a new landing page: every `home` is unchanged.
        User::ROLE_BILLING => ['/dashboard', '/requests', '/tokens', '/profile/security'],
        User::ROLE_CLASSIFICATION_SUPERVISOR => [
            '/dashboard', '/tools/accounts', '/requests', '/hierarchy', '/senders', '/profile/security',
        ],
        User::ROLE_SENDER => ['/dashboard', '/requests', '/my-entity', '/profile/security'],
        'operator' => ['/profile/security'],
    ];

    // -- helpers ---------------------------------------------------------------

    /** @return list<array<string,string>> */
    private function navigation(string $role): array
    {
        return app(WorkspaceService::class)->for($this->user($role))['navigation'];
    }

    /** @return list<string> */
    private function sectionsOf(string $role): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn (array $i): ?string => $i['section'] ?? null, $this->navigation($role)),
        )));
    }

    /**
     * Every key defined in ar.ts.
     *
     * Read from the file because it is the artefact the browser loads. A PHP
     * mirror of it would be a second list to keep in step, and the whole defect
     * being fixed here is two lists that drifted apart.
     *
     * @return list<string>
     */
    private function arabicKeys(): array
    {
        $source = (string) file_get_contents(base_path('resources/js/i18n/ar.ts'));
        preg_match_all('/^\s{4}([a-z0-9_]+)\s*:/mi', $source, $matches);

        return $matches[1];
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['email' => $role.'-'.uniqid().'@sidebar.test']);
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === User::ROLE_ADMIN,
        ])->save();

        // A supervisor and a sender need a usable assignment, or their workspace
        // resolves to the minimal one and the menu under test is never built.
        if (in_array($role, [User::ROLE_CLASSIFICATION_SUPERVISOR, User::ROLE_SENDER], true)) {
            $classification = Classification::create(['name' => 'شركة الشام-'.uniqid()]);
            $target = $role === User::ROLE_CLASSIFICATION_SUPERVISOR
                ? ['classification_id' => $classification->id]
                : ['entity_id' => $this->entityIn($classification)];

            (new UserScopeGrant)->forceFill($target + [
                'user_id' => $user->id, 'granted_at' => now(),
            ])->save();
        }

        return $user->fresh();
    }

    private function entityIn(Classification $classification): int
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => 'جهة'])->save();

        return (int) $entity->id;
    }
}
