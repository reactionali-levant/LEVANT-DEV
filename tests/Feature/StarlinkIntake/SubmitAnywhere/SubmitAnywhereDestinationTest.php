<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake\SubmitAnywhere;

use App\Models\User;
use App\Modules\StarlinkIntake\Services\EntityBound\ExistingAccountResolution;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Intake\SubmitAnywhereFixture;
use Tests\TestCase;

/**
 * Where `starlink-intake.requests.submit-anywhere` lets a requester file, as
 * `RequestDestinationService` decides it — the one decision the bot, the web
 * and the final checks read.
 *
 * Without the permission nothing moves. With it, a Sender, a Supervisor or an
 * Operator may file for every active Entity under an active Classification,
 * at the Places assigned to the Entity chosen, and against any account placed
 * at such a destination — and still not for anything inactive, and still
 * only if they were a requester to begin with.
 */
final class SubmitAnywhereDestinationTest extends TestCase
{
    use RefreshDatabase;
    use SubmitAnywhereFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSubmitAnywhere();
    }

    /** @return iterable<string,array{string}> */
    public static function requesters(): iterable
    {
        yield 'Sender' => ['sender'];
        yield 'Classification Supervisor' => ['supervisorA'];
        yield 'Operator' => ['operatorA'];
    }

    // ---- B. without it, nothing changes -----------------------------------------------------

    #[DataProvider('requesters')]
    public function test_without_the_permission_each_requester_keeps_their_own_scope(string $who): void
    {
        $user = $this->{$who};

        $this->assertSame([$this->ea->id], $this->entityIds($user));
        $this->assertSame([], $this->service()->authorizedPlacesFor($user, $this->eb)->all());
        $this->assertNull($this->service()->authorizeFinalDestination($user, $this->eb, $this->pb1));
        $this->assertNull($this->service()->authorizeExistingAccount($user, '2400'));
        // The control: their own branch still works.
        $this->assertNotNull($this->service()->authorizeFinalDestination($user, $this->ea, $this->pa));
        $this->assertNotNull($this->service()->authorizeExistingAccount($user, '1300'));
    }

    // ---- C/D/E. with it, every active destination -------------------------------------------

    #[DataProvider('requesters')]
    public function test_with_the_permission_every_active_entity_is_a_destination(string $who): void
    {
        $user = $this->{$who};
        $this->grantAnywhere($user);

        $this->assertSame(
            [$this->ea->id, $this->eb->id, $this->eb2->id],
            $this->entityIds($user),
            'an inactive Entity or an Entity under an inactive Classification was offered',
        );

        $destination = $this->service()->authorizeFinalDestination($user, $this->eb, $this->pb1);
        $this->assertNotNull($destination);
        $this->assertSame(
            ['classification_id' => $this->b->id, 'entity_id' => $this->eb->id, 'distribution_place_id' => $this->pb1->id],
            $destination->columns(),
        );
    }

    #[DataProvider('requesters')]
    public function test_the_places_are_the_chosen_entitys_active_assignments_only(string $who): void
    {
        $user = $this->{$who};
        $this->grantAnywhere($user);

        $this->assertSame([$this->pb1->id, $this->pb2->id], $this->service()->authorizedPlacesFor($user, $this->eb)->pluck('id')->all());
        $this->assertSame([$this->pb3->id], $this->service()->authorizedPlacesFor($user, $this->eb2)->pluck('id')->all());

        // A Place of another Entity — the holder may file there too, but not as this Entity.
        $this->assertNull($this->service()->resolvePlaceCodeFor($user, $this->eb, $this->pb3->public_code));
        $this->assertNull($this->service()->authorizeFinalDestination($user, $this->eb, $this->pb3));
        // An inactive Place, an inactive assignment.
        $this->assertNull($this->service()->authorizeFinalDestination($user, $this->eb, $this->pbDead));
        $this->assertNull($this->service()->authorizeFinalDestination($user, $this->eb, $this->pbUnlinked));
        // An inactive Entity; an active Entity under an inactive Classification.
        $this->assertNull($this->service()->resolveEntityCodeFor($user, $this->ebDead->public_code));
        $this->assertNull($this->service()->resolveEntityCodeFor($user, $this->ec->public_code));
        $this->assertNull($this->service()->authorizeFinalDestination($user, $this->ec, $this->pc));
        $this->assertSame([], $this->service()->authorizedPlacesFor($user, $this->ec)->all());
        // The controls.
        $this->assertSame($this->eb->id, $this->service()->resolveEntityCodeFor($user, $this->eb->public_code)?->id);
        $this->assertSame($this->pb2->id, $this->service()->resolvePlaceCodeFor($user, $this->eb, $this->pb2->public_code)?->id);
    }

    public function test_one_entity_with_one_place_is_no_longer_unambiguous_once_the_estate_is_open(): void
    {
        $this->assertSame($this->pa->id, $this->service()->resolveSingleDestinationWhenUnambiguous($this->sender)?->place->id);

        $this->grantAnywhere($this->sender);

        $this->assertNull($this->service()->resolveSingleDestinationWhenUnambiguous($this->sender), 'a destination was chosen for somebody with three branches');
    }

    // ---- F. it creates no requester ---------------------------------------------------------

    /** @return iterable<string,array{string}> */
    public static function nonRequesters(): iterable
    {
        yield 'administrator' => [User::ROLE_ADMIN];
        yield 'employee' => [User::ROLE_EMPLOYEE];
        yield 'billing' => [User::ROLE_BILLING];
    }

    #[DataProvider('nonRequesters')]
    public function test_the_permission_alone_makes_nobody_a_requester(string $role): void
    {
        $user = User::factory()->create(['email' => 'nobody-'.$role.'@anywhere.test']);
        $user->forceFill(['role' => $role, 'is_admin' => $role === User::ROLE_ADMIN])->save();
        $this->grantAnywhere($user->fresh());

        $this->assertSame([], $this->entityIds($user->fresh()));
        $this->assertNull($this->service()->authorizeFinalDestination($user->fresh(), $this->eb, $this->pb1));
        $this->assertSame(
            ExistingAccountResolution::ACTOR_MAY_NOT_SUBMIT,
            $this->service()->resolveExistingAccount($user->fresh(), '2400')->reason,
        );
    }

    public function test_billing_can_never_use_it_even_as_an_operator(): void
    {
        // A billing user who is also an active Operator IS a requester — in
        // the Classification they serve, and never beyond it.
        $this->operatorA->forceFill(['role' => User::ROLE_BILLING])->save();
        $this->grantAnywhere($this->operatorA->fresh());

        $this->assertFalse(app(PlatformPermissionService::class)->allows($this->operatorA->fresh(), PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE));
        $this->assertSame([$this->ea->id], $this->entityIds($this->operatorA->fresh()));
    }

    public function test_a_disabled_holder_files_nowhere(): void
    {
        $this->grantAnywhere($this->sender);
        $this->sender->forceFill(['disabled_at' => now()])->save();

        $this->assertSame([], $this->entityIds($this->sender->fresh()));
    }

    // ---- G. existing accounts ---------------------------------------------------------------

    /** @return iterable<string,array{string,string}> */
    public static function identifiers(): iterable
    {
        yield 'account number' => ['2400', 'account_number'];
        yield 'Serial' => ['UTSERIAL2400', 'serial_number'];
        yield 'UT' => ['UT2400TERMINAL', 'ut_number'];
        yield 'KIT' => ['KIT2400', 'kit_number'];
        yield 'ACC' => ['ACC-2400-0000', 'acc_number'];
    }

    #[DataProvider('identifiers')]
    public function test_an_exact_identifier_resolves_an_account_anywhere(string $identifier, string $column): void
    {
        $this->assertNull($this->service()->authorizeExistingAccount($this->sender, $identifier), 'it resolved before the grant');

        $this->grantAnywhere($this->sender);
        $resolution = $this->service()->resolveExistingAccount($this->sender, $identifier);

        $this->assertSame($this->accountB->id, $resolution->target?->account->id);
        $this->assertSame($column, $resolution->matchedBy);
        $this->assertSame($this->b->id, $resolution->target->destination->classification->id);
        // Exact, never partial: a prefix of the same number resolves nothing.
        $this->assertNull($this->service()->authorizeExistingAccount($this->sender, substr($identifier, 0, -1)));
    }

    public function test_every_unusable_account_is_the_same_refusal(): void
    {
        $this->grantAnywhere($this->sender);
        // Under an inactive Classification; under an inactive Entity — and one
        // that is not there at all.
        $this->account('3500', $this->c, $this->ec, $this->pc);
        $this->account('3800', $this->b, $this->ebDead, $this->pb1);

        foreach (['9999', '3500', '3800'] as $number) {
            $this->assertNull($this->service()->authorizeExistingAccount($this->sender, $number), "{$number} was usable");
        }
        // The control.
        $this->assertNotNull($this->service()->authorizeExistingAccount($this->sender, '2400'));
    }

    /**
     * An account at a Place whose assignment is off, and one with no Place,
     * used to be on the list above. The Entity is the boundary and a Place is
     * optional metadata (owner, 2026-10-20): both are usable across the open
     * estate as at home — filed against their live Entity with no Place.
     */
    public function test_an_account_whose_place_is_retired_or_missing_is_filed_without_one(): void
    {
        $this->grantAnywhere($this->sender);
        $this->account('3600', $this->b, $this->eb, $this->pbUnlinked);
        $this->account('3700', $this->b, $this->eb, $this->pb1)->forceFill(['distribution_place_id' => null])->save();

        foreach (['3600', '3700'] as $number) {
            $target = $this->service()->authorizeExistingAccount($this->sender, $number);
            $this->assertNotNull($target, "{$number} was refused for its Place");
            $this->assertSame($this->eb->id, $target->columns()['entity_id']);
            $this->assertNull($target->columns()['distribution_place_id']);
        }
    }

    public function test_a_cross_column_collision_fails_closed_across_the_open_estate(): void
    {
        // The A account's Serial is spelled like B's account number. In the
        // home scope that is one account; the holder's wider scope holds both
        // rows, and neither is picked.
        $this->accountA->forceFill(['serial_number' => '2400'])->save();
        $this->assertSame($this->accountA->id, $this->service()->authorizeExistingAccount($this->sender, '2400')?->account->id, 'the control: in the home scope it is one account');

        $this->grantAnywhere($this->sender);

        $resolution = $this->service()->resolveExistingAccount($this->sender, '2400');
        $this->assertNull($resolution->target);
        $this->assertSame(ExistingAccountResolution::AMBIGUOUS, $resolution->reason);
    }

    // ---- the scope it was filed under -------------------------------------------------------

    public function test_the_scope_names_the_exception_only_where_the_assignment_does_not_reach(): void
    {
        $this->grantAnywhere($this->sender);

        $this->assertTrue($this->service()->isAssignedEntityFor($this->sender, $this->ea->id));
        $this->assertFalse($this->service()->isAssignedEntityFor($this->sender, $this->eb->id));
        $this->assertSame(RequestDestinationService::SCOPE_ASSIGNED, $this->service()->submissionScopeFor($this->sender, $this->ea->id));
        $this->assertSame(RequestDestinationService::SCOPE_EXPLICIT_ANYWHERE, $this->service()->submissionScopeFor($this->sender, $this->eb->id));
    }

    // ---- revocation -------------------------------------------------------------------------

    public function test_a_revoked_grant_ends_on_the_next_question(): void
    {
        $this->grantAnywhere($this->sender);
        $this->assertContains($this->eb->id, $this->entityIds($this->sender));

        $this->revokeAnywhere($this->sender);

        $this->assertSame([$this->ea->id], $this->entityIds($this->sender));
        $this->assertNull($this->service()->authorizeFinalDestination($this->sender, $this->eb, $this->pb1));
        $this->assertNull($this->service()->authorizeExistingAccount($this->sender, '2400'));
    }

    /** @return list<int> */
    private function entityIds(User $user): array
    {
        return $this->service()->authorizedEntitiesFor($user)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function service(): RequestDestinationService
    {
        return app(RequestDestinationService::class);
    }
}
