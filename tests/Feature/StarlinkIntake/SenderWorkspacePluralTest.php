<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «جهاتي ومواقعي» — every branch, and the codes that name them.
 *
 * This is the screen that makes the Telegram flow usable: the bot sends codes
 * and nothing else, so somebody has to be able to find out which code means
 * which place. A page behind a session and two-factor is the right place for
 * that; a chat message is not.
 *
 * Two properties matter and they pull in opposite directions, which is why
 * both are asserted here:
 *
 *  - names ARE shown, because that is the whole point of the page
 *  - what it lists is exactly what the bot would offer, because if the two
 *    disagree somebody copies a code the bot then refuses and has no way to
 *    tell which is wrong
 */
final class SenderWorkspacePluralTest extends TestCase
{
    use RefreshDatabase;

    private Classification $shams;

    private User $sender;

    private Entity $first;

    private Entity $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->shams = Classification::create(['name' => 'شركة الشام']);
        $this->first = $this->entity('جهة أولى');
        $this->second = $this->entity('جهة ثانية');

        $this->place($this->first, 'مدرسة الزهور');
        $this->place($this->first, 'مدرسة النور');
        $this->place($this->second, 'مستودع الفرات');

        $this->sender = User::factory()->create([
            'email' => 'sender@example.test',
            'telegram_chat_id' => '700100',
        ]);
        $this->sender->forceFill(['role' => User::ROLE_SENDER])->save();

        foreach ([$this->first, $this->second] as $entity) {
            (new UserScopeGrant)->forceFill([
                'user_id' => $this->sender->id, 'entity_id' => $entity->id, 'granted_at' => now(),
            ])->save();
        }

        (new IntakeSender)->forceFill([
            'telegram_id' => '700100',
            'label' => 'مرسل',
            'classification_id' => $this->shams->id,
            'entity_id' => $this->first->id,
            'user_id' => $this->sender->id,
            'is_active' => true,
        ])->save();
    }

    public function test_it_lists_every_assigned_entity_with_its_own_places(): void
    {
        $this->loginAsSender();
        $body = $this
            ->getJson('/api/platform/intake/my-entities')
            ->assertOk()
            ->json();

        $this->assertCount(2, $body['entities']);

        $byName = collect($body['entities'])->keyBy('name');

        $this->assertSame(2, count($byName['جهة أولى']['places']));
        $this->assertSame(1, count($byName['جهة ثانية']['places']));
    }

    public function test_names_are_shown_here_because_this_is_the_authenticated_web(): void
    {
        // The deliberate asymmetry. Telegram gets codes; this page is on our
        // own servers behind a session, and it exists so somebody can learn
        // which code is which.
        $this->loginAsSender();
        $body = $this
            ->getJson('/api/platform/intake/my-entities')
            ->assertOk()
            ->json();

        $wire = json_encode($body, JSON_UNESCAPED_UNICODE);

        $this->assertStringContainsString('جهة أولى', $wire);
        $this->assertStringContainsString('مدرسة الزهور', $wire);
        $this->assertStringContainsString('شركة الشام', $wire);
    }

    public function test_every_listed_row_carries_the_code_the_bot_would_accept(): void
    {
        $this->loginAsSender();
        $body = $this
            ->getJson('/api/platform/intake/my-entities')
            ->assertOk()
            ->json();

        foreach ($body['entities'] as $entity) {
            $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', (string) $entity['public_code']);

            foreach ($entity['places'] as $place) {
                $this->assertMatchesRegularExpression('/^[A-HJ-NP-Z2-9]{6}$/', (string) $place['public_code']);
            }
        }
    }

    public function test_it_never_lists_a_branch_the_sender_is_not_assigned_to(): void
    {
        $foreign = $this->entity('جهة غريبة');
        $this->place($foreign, 'موقع غريب');

        $this->loginAsSender();
        $body = $this
            ->getJson('/api/platform/intake/my-entities')
            ->assertOk()
            ->json();

        $names = array_column($body['entities'], 'name');

        $this->assertNotContains('جهة غريبة', $names);
    }

    public function test_a_retired_relationship_disappears_from_the_page(): void
    {
        /*
         * The page reads through the same service the bot does, so a
         * relationship an administrator switches off stops being listed here at
         * the same moment it stops being offered there.
         *
         * If they disagreed, somebody would copy a code from this page and be
         * refused in the chat, with nothing to tell them which of the two was
         * lying.
         */
        $place = DistributionPlace::query()->where('name', 'مدرسة النور')->firstOrFail();

        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->first->id)
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);

        $this->loginAsSender();
        $body = $this
            ->getJson('/api/platform/intake/my-entities')
            ->assertOk()
            ->json();

        $wire = json_encode($body, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('مدرسة النور', $wire);
        $this->assertStringContainsString('مدرسة الزهور', $wire);
    }

    public function test_a_shared_place_is_listed_under_both_of_its_entities(): void
    {
        $shared = DistributionPlace::query()->where('name', 'مستودع الفرات')->firstOrFail();
        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $this->first->id, 'distribution_place_id' => $shared->id],
            ['is_active' => true],
        );

        $this->loginAsSender();
        $body = $this
            ->getJson('/api/platform/intake/my-entities')
            ->assertOk()
            ->json();

        $byName = collect($body['entities'])->keyBy('name');

        foreach (['جهة أولى', 'جهة ثانية'] as $entityName) {
            $places = array_column($byName[$entityName]['places'], 'name');
            $this->assertContains('مستودع الفرات', $places, "the shared place is missing from [{$entityName}]");
        }
    }

    // -- helpers ---------------------------------------------------------------------

    /**
     * The route sits behind a verified second factor, as it does in
     * production. `actingAs` alone answers 403, and a test that lowered the
     * requirement would be testing a route nobody can reach.
     */
    private function loginAsSender(): void
    {
        app('auth')->forgetGuards();
        // Re-read before deciding: a helper may be called twice for the same
        // person, and the in-memory copy would not know they enrolled.
        $fresh = User::query()->findOrFail($this->sender->getKey());
        if (! app(TwoFactorService::class)->isEnrolled($fresh)) {
            $svc = app(TwoFactorService::class);
            $payload = $svc->beginSetup($fresh);
            $svc->confirmSetup($fresh, $this->totpCodeFor($payload['secret']));
            $fresh->refresh();
        }
        $this->actingAs($fresh);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | (int) strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $counter = (int) floor(time() / 30);
        $hash = hash_hmac('sha1', pack('N*', 0).pack('N*', $counter), $out, true);
        $offset = ord($hash[19]) & 0xF;
        $code = ((ord($hash[$offset]) & 0x7F) << 24
            | (ord($hash[$offset + 1]) & 0xFF) << 16
            | (ord($hash[$offset + 2]) & 0xFF) << 8
            | (ord($hash[$offset + 3]) & 0xFF)) % 1_000_000;

        return str_pad((string) $code, 6, '0', STR_PAD_LEFT);
    }

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->shams->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();
        app(DistributionPlacePublicCodeService::class)->assign($place);

        return $place->fresh();
    }
}
