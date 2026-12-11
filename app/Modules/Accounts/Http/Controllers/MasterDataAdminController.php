<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\AccountCapabilities;
use App\Modules\Accounts\Services\AccountScopeModeResolver;
use App\Modules\Accounts\Services\ClassificationIntakeConfigService;
use App\Modules\Accounts\Services\EntityPlaceAssignmentService;
use App\Modules\Accounts\Services\MasterDataQueryService;
use App\Modules\Accounts\Services\MasterDataService;
use App\Modules\Accounts\Services\ScopeGrantService;
use App\Modules\Accounts\Services\UserAssignmentService;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Administration for the Classification -> Entity -> Distribution Place
 * hierarchy.
 *
 * One controller serves all three levels. They differ only in their parent and
 * their permission, so triplicating this would triplicate the places a rule can
 * drift.
 *
 * Note this is the *account* hierarchy. `intake_parties` is a different thing
 * entirely — the Telegram routing party that owns senders, supervisors and
 * groups — and is only surfaced here as a read-only link.
 */
final class MasterDataAdminController extends Controller
{
    private const ERROR_STATUS = [
        'permission_denied' => 403,
        'target_not_found' => 404,
        'classification_not_found' => 404,
        'entity_not_found' => 404,
        'record_in_use' => 409,
        'invalid_level' => 404,
        // Entity-to-Place relationships. "Already exists" and "crosses a
        // classification" are conflicts, not bad requests: the caller asked for
        // something coherent that the current state refuses.
        'distribution_place_not_found' => 404,
        'relationship_not_found' => 404,
        'relationship_already_exists' => 409,
        'relationship_crosses_classification' => 409,
        // A sender's or supervisor's grant is their intake assignment, owned by
        // the Sender / Supervisor management flows — same answer as the access
        // page's scope routes.
        'assignment_role_scope' => 409,
        // Reactivating a linked supervisor whose user no longer matches it.
        'role_conflict' => 409,
        'telegram_conflict' => 409,
        // A chat another identity answers to: the same answer as the Users,
        // Sender and Supervisor pages give it.
        'intake_chat_in_use' => 409,
        // Attaching or detaching your own Operator, or adding yourself as a
        // Supervisor — the Intake self-guard, same answer as its own pages.
        'cannot_self' => 422,
    ];

    public function __construct(
        private readonly MasterDataQueryService $queries,
        private readonly MasterDataService $masterData,
        private readonly ScopeGrantService $grants,
        private readonly AccountCapabilities $capabilities,
        private readonly PlatformPermissionService $permissions,
        private readonly ClassificationIntakeConfigService $intake,
        private readonly UserAssignmentService $assignments,
        private readonly EntityPlaceAssignmentService $placeAssignments,
        private readonly AccountScopeModeResolver $scopeModes,
    ) {}

    public function index(Request $request, string $level): JsonResponse
    {
        if (! $this->isLevel($level)) {
            return $this->fail('invalid_level');
        }
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'is_active' => ['nullable', 'boolean'],
            'classification_id' => ['nullable', 'integer', 'min:1'],
            'entity_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        // A scope-bound actor's classification wins over anything in the
        // query string. This is the line that makes cross-branch listing
        // impossible rather than merely discouraged.
        $bound = $this->boundClassificationId($request);
        if ($bound !== null) {
            $filters['classification_id'] = $bound;
            if ($level === 'classifications') {
                // Its own classification is the only one it may see listed.
                $filters['id'] = $bound;
            }
        }

        // Decided here, from the actor, and passed as its own argument rather
        // than smuggled into `$filters` — which is request data, and which
        // `validate()` has already reduced to the declared keys above, so
        // nothing the caller sent can reach the query as an authorisation fact.
        //
        // The same boolean governs two things that must never disagree: whether
        // the code is readable in the response, and whether it participates in
        // the search at all. Splitting them is what produced the disclosure —
        // a hidden field is still resolvable if the query still matches on it.
        $codes = $this->canReadPublicCodes($request);

        $page = $this->queries->paginate($level, $filters, $codes, $this->assignmentConfinement($level, $bound));

        return response()->json([
            'items' => array_map(fn (Model $r): array => $this->shape($level, $r, $codes, $bound), $page->items()),
            'meta' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
            'capabilities' => $this->masterDataCapabilities($request),
        ]);
    }

    public function show(Request $request, string $level, int $id): JsonResponse
    {
        if (! $this->isLevel($level)) {
            return $this->fail('invalid_level');
        }
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $bound = $this->boundClassificationId($request);
        $record = $this->queries->find($level, $id, $this->assignmentConfinement($level, $bound));
        if ($record === null) {
            return $this->fail('target_not_found');
        }

        // A record in somebody else's branch answers exactly as one that does
        // not exist, so a scoped actor cannot walk ids to learn the shape of
        // the rest of the organisation.
        if ($bound !== null && ! $this->recordBelongsToClassification($level, $record, $bound)) {
            return $this->fail('target_not_found');
        }

        // Who holds a scope grant on this record is an access-control fact. A
        // caller who cannot administer grants has no reason to enumerate them.
        //
        // What they get back is still a users MAP with both lists — withholding
        // changes the contents, never the shape. Returning a bare [] here is
        // what crashed all three detail pages: PHP serialises an empty list as
        // a JSON array, the client read `users.direct.length` on it, and
        // `undefined.length` threw.
        $canManageGrants = $this->canManageGrants($request);

        // The intake configuration a classification owns. This replaced a
        // read-only list of "linked intake parties", which showed the
        // relationship but let nobody manage it.
        //
        // Gated on the intake-management permission, not on canView: it carries
        // Telegram chat and topic ids, which are routing configuration and no
        // business of an ordinary account viewer.
        $isClassification = $level === 'classifications';
        $canManageIntake = $isClassification && $this->canManageIntake($request);
        $codes = $this->canReadPublicCodes($request);

        return response()->json([
            'record' => $this->shape($level, $record, $codes, $bound),
            'children' => $this->children($level, $record, $codes),
            'users' => $this->usersPayload($canManageGrants ? $this->queries->assignedUsers($level, $record) : null),
            // Withheld is not the same fact as empty, and a client that cannot
            // tell them apart shows "no users have access" to someone who was
            // simply not allowed to look. These two booleans are the difference.
            'users_withheld' => ! $canManageGrants,
            'intake' => $canManageIntake ? $this->intake->configFor($record) : null,
            // True only for a classification the caller may not administer.
            // An entity or a place has no intake configuration at all, so its
            // null means "not applicable" and the section is not rendered.
            'intake_withheld' => $isClassification && ! $canManageIntake,
            // Places this Entity could be given, for the share control. Always
            // a list — an empty one means "nothing left to share", which the
            // page words differently from "you may not share".
            'shareable_places' => $this->shareablePlaces($request, $level, $record),
            // The same relationship from the Place's end: Entities this Place
            // could be given. Always a list, like `shareable_places`.
            'linkable_entities' => $this->linkableEntities($request, $level, $record),
            'capabilities' => $this->masterDataCapabilities($request),
        ]);
    }

    /**
     * Entities a Place could be linked to, for the picker on the Place's page.
     *
     * Asked of `EntityPlaceAssignmentService` — the service that decides the
     * write — so the options and the links it accepts are one set. The link and
     * unlink themselves go through the Entity routes, the same writes the
     * Entity page makes; this page is the other end of one relationship and
     * gets no second write path.
     *
     * @return list<array<string,mixed>>
     */
    private function linkableEntities(Request $request, string $level, Model $record): array
    {
        if ($level !== 'distribution-places' || ! $record instanceof DistributionPlace) {
            return [];
        }
        $actor = User::query()->find($request->user()?->id);
        if ($actor === null) {
            return [];
        }

        return $this->placeAssignments->linkableEntitiesFor($actor, $record)
            ->map(fn (Entity $entity): array => [
                'id' => (int) $entity->getKey(),
                'name' => (string) $entity->name,
                // Which Classification it is in: a global manager sharing a
                // depot across companies must see whose branch they are adding.
                'classification_name' => (string) ($entity->classification?->name ?? ''),
            ])->values()->all();
    }

    /**
     * A scoped viewer's own Classification, for the Place queries — whose
     * relationships they are shown. Null (everybody's) for anybody else.
     */
    private function assignmentConfinement(string $level, ?int $bound): ?int
    {
        return $level === 'distribution-places' ? $bound : null;
    }

    /**
     * Places an Entity does not already use, for the share picker.
     *
     * Part of the detail payload rather than its own endpoint. The list is
     * small, it is only ever wanted on this page, and folding it in keeps the
     * options and the buttons behind the same permission — a picker that can be
     * fetched by somebody who cannot act on it is a disclosure with no purpose.
     *
     * Confined to the Entity's own Classification, which is the same rule the
     * service enforces on the write. Offering a Place it would then refuse
     * would make the refusal look like a bug.
     *
     * @return list<array<string,mixed>>
     */
    private function shareablePlaces(Request $request, string $level, Model $record): array
    {
        if ($level !== 'entities') {
            return [];
        }

        $actor = User::query()->find($request->user()?->id);
        if ($actor === null || $actor->isDisabled()) {
            return [];
        }
        $mayManage = $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)
            || $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN);
        if (! $mayManage) {
            return [];
        }

        /*
         * Exactly what the write would accept, and asked of the same service.
         *
         * A global place manager may link across Classifications, so the picker
         * offers the whole estate. A scoped one may not, so it offers their own
         * branch. Computing that boundary here from a second reading of the
         * permissions is how the two drift apart — the screen offering
         * something that is then refused, or hiding something that would have
         * been allowed.
         *
         * The write does not trust this either way. Withholding an option is a
         * courtesy; the service re-decides on every link.
         */
        $crossAllowed = $this->placeAssignments->mayCrossClassifications($actor);

        return DistributionPlace::query()
            ->with('entity:id,name')
            ->where('is_active', true)
            ->when(! $crossAllowed, fn ($q) => $q->whereHas(
                'entity',
                fn ($inner) => $inner->where('classification_id', $record->classification_id),
            ))
            // Already linked — active or retired — is not a candidate. A
            // retired one is brought back from its own row, where the page can
            // say that is what is happening.
            ->whereNotExists(function ($q) use ($record): void {
                $q->selectRaw('1')
                    ->from('entity_distribution_place_assignments as epa')
                    ->whereColumn('epa.distribution_place_id', 'distribution_places.id')
                    ->where('epa.entity_id', $record->getKey());
            })
            ->orderBy('name_normalized')
            ->get(['id', 'name', 'entity_id'])
            ->map(fn (DistributionPlace $p): array => [
                'id' => (int) $p->getKey(),
                'name' => (string) $p->name,
                // Which Entity it was created under, so somebody sharing a
                // depot can see whose it is rather than picking a name twice.
                'entity_name' => (string) ($p->entity?->name ?? ''),
            ])->values()->all();
    }

    public function store(Request $request, string $level): JsonResponse
    {
        if (! $this->isLevel($level)) {
            return $this->fail('invalid_level');
        }

        $rules = [
            'name' => ['required', 'string', 'max:160'],
            'short_name' => ['nullable', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:32'],
        ];
        if ($level === 'entities') {
            $rules['classification_id'] = ['required', 'integer', 'min:1'];
        }
        if ($level === 'distribution-places') {
            $rules['entity_id'] = ['required', 'integer', 'min:1'];
            // Sent by the cascading form; revalidated so a hand-crafted request
            // cannot pair an entity with the wrong classification.
            $rules['classification_id'] = ['nullable', 'integer', 'min:1'];
        }
        $data = $request->validate($rules);

        try {
            $actor = $this->actor($request);
            $record = match ($level) {
                'classifications' => $this->masterData->createClassification(
                    $actor, $data['name'], $data['short_name'] ?? null, $data['code'] ?? null,
                ),
                'entities' => $this->masterData->createEntity(
                    $actor, (int) $data['classification_id'], $data['name'],
                    $data['short_name'] ?? null, $data['code'] ?? null,
                ),
                default => $this->createPlace($actor, $data),
            };
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->json([
            'record' => $this->shapeFresh($request, $level, (int) $record->getKey()),
        ], 201);
    }

    public function update(Request $request, string $level, int $id): JsonResponse
    {
        if (! $this->isLevel($level)) {
            return $this->fail('invalid_level');
        }
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'short_name' => ['sometimes', 'nullable', 'string', 'max:60'],
            'code' => ['sometimes', 'nullable', 'string', 'max:32'],
            /*
             * Classifications only, and refused rather than ignored elsewhere.
             *
             * Only a Classification has the column. Accepting the key for an
             * Entity or a Place and dropping it would answer 200 to a caller
             * who believes they have just configured something — the shape of
             * mistake that is found months later by somebody wondering why the
             * setting "stopped working".
             */
            'telegram_show_entity_names' => [
                'sometimes',
                'boolean',
                Rule::prohibitedIf($level !== 'classifications'),
            ],
            // Classifications only, refused elsewhere, for the reason above.
            'new_activation_book_number_enabled' => [
                'sometimes',
                'boolean',
                Rule::prohibitedIf($level !== 'classifications'),
            ],
        ]);

        /*
         * Fresh 2FA is the route's, not this method's.
         *
         * `telegram_show_entity_names` decides whether internal branch names
         * are disclosed through a third party's servers, which is exactly the
         * profile `2fa.fresh:15` exists for — and this route is already inside
         * that group, along with every other master-data admin write. A second
         * check here would be a guard the middleware always reaches first: it
         * could never fail, and a reader would take it for the thing enforcing
         * the rule.
         */
        try {
            $this->masterData->update($this->actor($request), $this->queries->singular($level), $id, $data);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->json([
            'record' => $this->shapeFresh($request, $level, $id),
        ]);
    }

    public function setStatus(Request $request, string $level, int $id): JsonResponse
    {
        if (! $this->isLevel($level)) {
            return $this->fail('invalid_level');
        }
        $data = $request->validate(['is_active' => ['required', 'boolean']]);

        try {
            $this->masterData->setActive($this->actor($request), $this->queries->singular($level), $id, (bool) $data['is_active']);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->json([
            'record' => $this->shapeFresh($request, $level, $id),
        ]);
    }

    /**
     * The record as this caller may see it after a write — the same
     * confinement the list and the detail apply, so a scoped Supervisor's save
     * does not answer with another Classification's relationships.
     *
     * @return array<string,mixed>
     */
    private function shapeFresh(Request $request, string $level, int $id): array
    {
        $bound = $this->boundClassificationId($request);

        return $this->shape(
            $level,
            $this->queries->find($level, $id, $this->assignmentConfinement($level, $bound)),
            $this->canReadPublicCodes($request),
            $bound,
        );
    }

    public function assignUser(Request $request, string $level, int $id): JsonResponse
    {
        if (! $this->isLevel($level)) {
            return $this->fail('invalid_level');
        }
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);

        $target = User::query()->notDeleted()->find($data['user_id']);
        if ($target === null) {
            return $this->fail('user_not_found', 404);
        }

        try {
            $this->grants->grant($this->actor($request), $target, $this->queries->singular($level), $id);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->usersResponse($level, $id);
    }

    public function revokeUser(Request $request, string $level, int $id): JsonResponse
    {
        if (! $this->isLevel($level)) {
            return $this->fail('invalid_level');
        }
        $data = $request->validate(['user_id' => ['required', 'integer', 'min:1']]);

        $target = User::query()->notDeleted()->find($data['user_id']);
        if ($target === null) {
            return $this->fail('user_not_found', 404);
        }

        try {
            $this->grants->revoke($this->actor($request), $target, $this->queries->singular($level), $id);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return $this->usersResponse($level, $id);
    }

    // ---- which Places an Entity uses -------------------------------------
    //
    // The management side of the many-to-many. `distribution_places.entity_id`
    // still names the Entity a Place was created under; which Entities may
    // *route to* it is this table, and these two endpoints are the only way an
    // administrator expresses it. The alternative was direct SQL, which is
    // exactly what this exists to avoid.

    /**
     * Let this Entity use a Place, or bring back a relationship it retired.
     *
     * Both records are re-read inside the service and the actor's authority is
     * re-checked there, so a forged id in the URL buys nothing.
     */
    public function linkPlace(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['distribution_place_id' => ['required', 'integer', 'min:1']]);

        return $this->placeAssignment($request, fn (User $actor): array => [
            'assignment' => $this->shapeAssignment(
                $this->placeAssignments->link($actor, $id, (int) $data['distribution_place_id']),
            ),
        ]);
    }

    /**
     * Stop this Entity using a Place. The Place is untouched.
     *
     * A DELETE that deactivates, like the supervisor one above and for the same
     * reason: requests already filed against the pair still name it, and the
     * other Entities sharing the Place must not notice.
     */
    public function unlinkPlace(Request $request, int $id, int $placeId): JsonResponse
    {
        return $this->placeAssignment($request, fn (User $actor): array => [
            'assignment' => $this->shapeAssignment(
                $this->placeAssignments->deactivate($actor, $id, $placeId),
            ),
        ]);
    }

    /**
     * @param  callable(User):array<string,mixed>  $action
     */
    private function placeAssignment(Request $request, callable $action): JsonResponse
    {
        // A first gate so a caller with no business here is refused before any
        // record is read; the service checks again, including the branch, so a
        // direct service call is authorised too.
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $actor = User::query()->find($request->user()?->id);
        if ($actor === null || $actor->isDisabled()) {
            return $this->fail('forbidden', 403);
        }

        try {
            return response()->json($action($actor));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    /** @return array<string,mixed> */
    private function shapeAssignment(EntityDistributionPlaceAssignment $assignment): array
    {
        return [
            'entity_id' => (int) $assignment->entity_id,
            'distribution_place_id' => (int) $assignment->distribution_place_id,
            'is_active' => (bool) $assignment->is_active,
        ];
    }

    /**
     * Candidate users for the assign dropdown.
     *
     * Never a sender or classification supervisor: `ScopeGrantService` refuses
     * them every generic grant, so offering them would be a choice that always
     * fails.
     */
    public function assignableUsers(Request $request): JsonResponse
    {
        if (! $this->canManageGrants($request)) {
            return $this->fail('permission_denied');
        }
        $search = trim((string) $request->query('search', ''));

        $users = User::query()
            ->whereNull('disabled_at')
            ->whereNotIn('role', array_keys(User::ROLE_ASSIGNMENT_COLUMN))
            ->when($search !== '', fn ($q) => $q->where(fn ($inner) => $inner
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('email', 'like', '%'.$search.'%')))
            ->orderBy('name')->limit(50)
            ->get(['id', 'name', 'email', 'role']);

        return response()->json(['options' => $users]);
    }

    /** @param array<string,mixed> $data */
    private function createPlace(User $actor, array $data): Model
    {
        $entity = Entity::query()->find((int) $data['entity_id']);
        if ($entity === null) {
            throw new InvalidArgumentException('entity_not_found');
        }
        if (($data['classification_id'] ?? null) !== null
            && (int) $entity->classification_id !== (int) $data['classification_id']) {
            throw new InvalidArgumentException('entity_outside_classification');
        }

        return $this->masterData->createDistributionPlace(
            $actor, $entity->id, $data['name'], $data['short_name'] ?? null, $data['code'] ?? null,
        );
    }

    private function usersResponse(string $level, int $id): JsonResponse
    {
        $record = $this->queries->find($level, $id);
        if ($record === null) {
            return $this->fail('target_not_found');
        }

        return response()->json(['users' => $this->usersPayload($this->queries->assignedUsers($level, $record))]);
    }

    /**
     * The one place the users map is built.
     *
     * A declared map must never reach the client as a JSON array, whatever the
     * caller's permissions or the query returned. String keys guarantee PHP
     * serialises this as an object even when both lists are empty, and the two
     * values are re-indexed so they cannot arrive as objects either.
     *
     * `null` means "withheld" — same shape, no contents.
     *
     * @param  array{direct?:list<array<string,mixed>>,inherited?:list<array<string,mixed>>}|null  $users
     * @return array{direct:list<array<string,mixed>>,inherited:list<array<string,mixed>>}
     */
    private function usersPayload(?array $users): array
    {
        return [
            'direct' => array_values($users['direct'] ?? []),
            'inherited' => array_values($users['inherited'] ?? []),
        ];
    }

    /**
     * May this caller read Distribution Place public codes?
     *
     * Not a new permission — three existing ones, and each is already the
     * authority over something strictly larger than a code:
     *
     * - places-manage: administers the record itself.
     * - places-manage-own: administers it inside one classification, and the
     *   listing is already confined to that classification by
     *   `boundClassificationId`, so "own only" needs nothing extra here.
     * - accounts.view.all: already sees every account and every place name,
     *   and already exports the code in the full account file.
     *
     * `canView` is deliberately *not* enough. It is held by `sender`, whose
     * hierarchy visibility predates this phase and is not something to widen
     * with an identifier the bot will later route on. A sender that needs a
     * code will be given the one place it may use, by a surface built for that.
     */
    private function canReadPublicCodes(Request $request): bool
    {
        $actor = User::query()->find($request->user()?->id);
        if ($actor === null || $actor->isDisabled()) {
            return false;
        }

        return $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)
            || $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN)
            || $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE)
            || $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN)
            || $this->scopeModes->isUnrestricted($actor);
    }

    /**
     * @param  int|null  $bound  a scoped viewer's Classification; see the Place
     *                           branch below
     * @return array<string,mixed>
     */
    private function shape(string $level, Model $record, bool $withPublicCode = true, ?int $bound = null): array
    {
        $base = [
            'id' => $record->getKey(),
            'name' => $record->name,
            'short_name' => $record->short_name,
            'code' => $record->code,
            'is_active' => (bool) $record->is_active,
            'created_by' => $record->createdBy?->name,
            'created_at' => $record->created_at?->toIso8601String(),
            'accounts_count' => (int) ($record->accounts_count ?? 0),
            'users_count' => $this->directGrantCount($level, (int) $record->getKey()),
        ];

        if ($level === 'classifications') {
            return $base + [
                'entities_count' => (int) ($record->entities_count ?? 0),
                'distribution_places_count' => (int) ($record->distribution_places_count ?? 0),
                // Only Classifications carry it, so only Classifications report
                // it — an always-false key on the other two levels would read
                // as a setting somebody could turn on.
                'telegram_show_entity_names' => (bool) $record->telegram_show_entity_names,
                'new_activation_book_number_enabled' => (bool) $record->new_activation_book_number_enabled,
            ];
        }
        if ($level === 'entities') {
            return $base + ($withPublicCode ? ['public_code' => $record->public_code] : []) + [
                'classification_id' => $record->classification_id,
                'classification_name' => $record->classification?->name,
                'classification_is_active' => $record->classification?->is_active,
                'distribution_places_count' => (int) ($record->distribution_places_count ?? 0),
            ];
        }

        // A Place a global manager created in another Classification and shared
        // into a scoped viewer's: its origin is that other company's branch,
        // which is not theirs to read. The relationships were already confined
        // by the query (`MasterDataQueryService::distributionPlacesQuery`).
        $originVisible = $bound === null || (int) $record->entity?->classification_id === $bound;

        // Distribution Places only. A Classification and an Entity have no
        // public code and must not grow a null one here — an absent key is a
        // clearer statement than a key that is always null.
        return $base + ($withPublicCode ? ['public_code' => $record->public_code] : []) + [
            // Compatibility-only origin fields. Current relationships are the
            // assignment rows below; a shared Place can legitimately have many.
            'entity_id' => $originVisible ? $record->entity_id : null,
            'entity_name' => $originVisible ? $record->entity?->name : null,
            'entity_is_active' => $originVisible ? $record->entity?->is_active : null,
            'classification_id' => $originVisible ? $record->entity?->classification_id : null,
            'classification_name' => $originVisible ? $record->entity?->classification?->name : null,
            'entities_count' => (int) ($record->entities_count ?? 0),
            // Detail carries relationship history; list queries deliberately
            // preload only a bounded current preview. `entities_count` remains
            // the authoritative active total in both responses.
            'assigned_entities' => $record->entityAssignments
                ->sortBy(fn (EntityDistributionPlaceAssignment $assignment): string => (string) $assignment->entity?->name)
                ->map(fn (EntityDistributionPlaceAssignment $assignment): array => [
                    'id' => (int) $assignment->entity_id,
                    'name' => (string) $assignment->entity?->name,
                    'is_active' => (bool) $assignment->entity?->is_active,
                    'assignment_is_active' => (bool) $assignment->is_active,
                ])->values()->all(),
        ];
    }

    /**
     * The next level down.
     *
     * Always a JSON array — empty for a distribution place, which has no
     * children, never null and never an object. `values()` before `all()` so a
     * filtered collection cannot arrive with gapped keys and serialise as a map.
     *
     * @return list<array<string,mixed>>
     */
    private function children(string $level, Model $record, bool $withPublicCode = true): array
    {
        if ($level === 'classifications') {
            return Entity::query()->where('classification_id', $record->getKey())
                ->withCount(['distributionPlaces', 'accounts'])
                ->orderBy('name_normalized')->get()
                ->map(fn (Entity $e): array => [
                    'id' => $e->id, 'name' => $e->name, 'is_active' => (bool) $e->is_active,
                    ...($withPublicCode ? ['public_code' => $e->public_code] : []),
                    'distribution_places_count' => (int) $e->distribution_places_count,
                    'accounts_count' => (int) $e->accounts_count,
                ])->values()->all();
        }
        if ($level === 'entities') {
            /*
             * Through the assignment table, not `distribution_places.entity_id`.
             *
             * A Place may serve several Entities now — a shared depot, a school
             * two branches hand over at — and the column names only the one it
             * was created under. Reading the column here would leave an
             * administrator who has just shared a Place looking at a page that
             * does not list it, with no way to tell whether the share worked.
             *
             * The backfill copied every column row into the table, so this is a
             * superset of what the column would have returned, never less.
             *
             * Retired assignments are listed too, flagged rather than hidden:
             * somebody deciding whether to bring one back has to be able to see
             * that it exists, and a Place that silently vanished from the page
             * looks like a Place that was deleted.
             */
            $assignments = EntityDistributionPlaceAssignment::query()
                ->with(['distributionPlace' => fn ($q) => $q->withCount('accounts')])
                ->where('entity_id', $record->getKey())
                ->get()
                ->filter(fn (EntityDistributionPlaceAssignment $a): bool => $a->distributionPlace !== null);

            // How many Entities each of these Places serves, in one query
            // rather than one per row. A count of 2 or more is what tells the
            // page that retiring this relationship will not free the Place.
            $sharing = EntityDistributionPlaceAssignment::query()
                ->whereIn('distribution_place_id', $assignments->pluck('distribution_place_id'))
                ->where('is_active', true)
                ->selectRaw('distribution_place_id, COUNT(*) as entities_count')
                ->groupBy('distribution_place_id')
                ->pluck('entities_count', 'distribution_place_id');

            return $assignments
                ->sortBy(fn (EntityDistributionPlaceAssignment $a): string => (string) $a->distributionPlace->name_normalized)
                ->map(function (EntityDistributionPlaceAssignment $a) use ($withPublicCode, $sharing): array {
                    $place = $a->distributionPlace;

                    return [
                        'id' => $place->id, 'name' => $place->name, 'is_active' => (bool) $place->is_active,
                        'accounts_count' => (int) $place->accounts_count,
                        // The relationship's own state, which is not the
                        // Place's. Retiring one branch's use of a shared depot
                        // leaves the depot active for everybody else, and a
                        // page showing only one of these two booleans cannot
                        // say which happened.
                        'assignment_is_active' => (bool) $a->is_active,
                        'is_shared' => (int) ($sharing[$place->id] ?? 0) > 1,
                        // The Entity detail page is where somebody looks up the
                        // code of one of its places, so it travels with the child
                        // row rather than costing a second request per place —
                        // behind the same gate as the record's own code.
                    ] + ($withPublicCode ? ['public_code' => $place->public_code] : []);
                })->values()->all();
        }

        return [];
    }

    private function directGrantCount(string $level, int $id): int
    {
        return UserScopeGrant::query()
            ->where($this->queries->grantColumn($level), $id)->count();
    }

    /** @return array<string,bool> */
    // ---- Telegram intake configuration -----------------------------------
    //
    // One classification owns its group, senders, supervisors and operators.
    // Every method delegates to ClassificationIntakeConfigService, which is the
    // only writer for those relations — the retired intake-party endpoints
    // delegate to the same service.

    /**
     * Where a retired intake-party URL should land.
     *
     * Old bookmarks and old Telegram messages still point at
     * /admin/intake/parties/{id}. Answering with the classification that party
     * maps to lets the client redirect to the specific record instead of
     * dropping the visitor on a list and losing what they were looking at.
     *
     * A party with no mapping returns null, and the client falls back to the
     * list — that is the only case where losing the target is unavoidable.
     */
    public function legacyPartyTarget(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request)) {
            return $this->fail('forbidden', 403);
        }

        $row = DB::table('intake_parties')->where('id', $id)->first(['id', 'classification_id']);
        if ($row === null) {
            return $this->fail('target_not_found');
        }

        return response()->json([
            'classification_id' => $row->classification_id === null ? null : (int) $row->classification_id,
        ]);
    }

    /**
     * Pickers for the intake section: groups, assignable senders, operators.
     *
     * Same gate as the configuration itself — it lists Telegram chat ids.
     */
    public function intakeOptions(Request $request, int $id): JsonResponse
    {
        if (! $this->canView($request) || ! $this->canManageIntake($request)) {
            return $this->fail('forbidden', 403);
        }

        $classification = Classification::query()->find($id);
        if ($classification === null) {
            return $this->fail('target_not_found');
        }

        return response()->json(['options' => $this->intake->optionsFor($classification)]);
    }

    public function setIntakeGroup(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'intake_group_id' => ['present', 'nullable', 'integer', 'min:1'],
        ]);

        return $this->intakeAction($request, $id, fn (User $actor, Classification $c): array => [
            'record' => $this->shape('classifications', $this->intake->setGroup($actor, $c, $data['intake_group_id'])),
        ]);
    }

    public function attachSender(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['sender_id' => ['required', 'integer', 'min:1']]);

        return $this->intakeAction($request, $id, fn (User $actor, Classification $c): array => [
            'sender' => $this->intake->attachSender($actor, $c, (int) $data['sender_id'])->only(['id', 'label', 'telegram_id', 'is_active']),
        ]);
    }

    public function detachSender(Request $request, int $id, int $senderId): JsonResponse
    {
        return $this->intakeAction($request, $id, function (User $actor, Classification $c) use ($senderId): array {
            $this->intake->detachSender($actor, $c, $senderId);

            return ['detached' => true];
        });
    }

    /**
     * Add a supervisor by naming the platform user who is one.
     *
     * `user_id` is the only shape: the name and the Telegram id are stored
     * against that user, and retyping them invented a second identity source
     * for one person — a typo produced a record the bot could never match and
     * nothing tied it to the account that signs in. The typed pair was kept for
     * clients that predated the selector and retired on 2026-10-16
     * (`supervisor_requires_user` in the service, for the deprecated party
     * endpoint too).
     */
    public function addSupervisor(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
        ]);

        return $this->intakeAction($request, $id, fn (User $actor, Classification $c): array => [
            'supervisor' => $this->intake->addSupervisor($actor, $c, $data)->only(['id', 'name', 'telegram_id', 'is_active']),
        ]);
    }

    public function updateSupervisor(Request $request, int $id, int $supervisorId): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'telegram_id' => ['sometimes', 'string', 'max:32', 'regex:/^-?\d{1,32}$/'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        return $this->intakeAction($request, $id, fn (User $actor, Classification $c): array => [
            'supervisor' => $this->intake->updateSupervisor($actor, $c, $supervisorId, $data)->only(['id', 'name', 'telegram_id', 'is_active']),
        ]);
    }

    /**
     * DELETE here means "take this supervisor off the rota", and always has.
     * The row keeps its primary key, so every approval that names it still
     * resolves.
     */
    public function disableSupervisor(Request $request, int $id, int $supervisorId): JsonResponse
    {
        return $this->intakeAction($request, $id, fn (User $actor, Classification $c): array => [
            'supervisor' => $this->intake->disableSupervisor($actor, $c, $supervisorId)->only(['id', 'name', 'telegram_id', 'is_active']),
            'deactivated' => true,
        ]);
    }

    /** Puts a deactivated supervisor back on the rota. */
    public function reactivateSupervisor(Request $request, int $id, int $supervisorId): JsonResponse
    {
        return $this->intakeAction($request, $id, fn (User $actor, Classification $c): array => [
            'supervisor' => $this->intake->reactivateSupervisor($actor, $c, $supervisorId)->only(['id', 'name', 'telegram_id', 'is_active']),
            'reactivated' => true,
        ]);
    }

    public function attachOperator(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['operator_id' => ['required', 'integer', 'min:1']]);

        return $this->intakeAction($request, $id, function (User $actor, Classification $c) use ($data): array {
            $this->intake->attachOperator($actor, $c, (int) $data['operator_id']);

            return ['attached' => true];
        });
    }

    public function detachOperator(Request $request, int $id, int $operatorId): JsonResponse
    {
        return $this->intakeAction($request, $id, function (User $actor, Classification $c) use ($operatorId): array {
            $this->intake->detachOperator($actor, $c, $operatorId);

            return ['detached' => true];
        });
    }

    /**
     * Shared shell for the intake-config endpoints: resolve the classification,
     * run the action, and always answer with the refreshed configuration so the
     * client never has to guess what changed.
     *
     * @param  callable(User, Classification):array<string,mixed>  $action
     */
    private function intakeAction(Request $request, int $id, callable $action): JsonResponse
    {
        // Two gates on purpose: this one keeps a caller without intake
        // administration out entirely, and the service re-checks so a direct
        // service call is authorised too.
        if (! $this->canView($request) || ! $this->canManageIntake($request)) {
            return $this->fail('forbidden', 403);
        }

        $classification = Classification::query()->find($id);
        if ($classification === null) {
            return $this->fail('target_not_found');
        }

        $actor = User::query()->find($request->user()?->id);
        if ($actor === null) {
            return $this->fail('forbidden', 403);
        }

        try {
            $result = $action($actor, $classification);
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }

        return response()->json($result + ['intake' => $this->intake->configFor($classification->refresh())]);
    }

    private function masterDataCapabilities(Request $request): array
    {
        $actor = User::query()->find($request->user()?->id);
        $can = fn (string $permission): bool => $actor !== null
            && ! $actor->isDisabled()
            && $this->permissions->allows($actor, $permission);
        // Intake configuration mirrors the service's own gate, which requires an
        // explicit grant, so the button and the endpoint agree.
        $canExplicit = fn (string $permission): bool => $actor !== null
            && ! $actor->isDisabled()
            && $this->permissions->hasExplicitPermission($actor, $permission);

        $canEntities = $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE)
            || $can(PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN);
        $canPlaces = $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)
            || $can(PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN);

        return [
            'can_create_classification' => $can(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            'can_update_classification' => $can(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            'can_deactivate_classification' => $can(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            // A classification supervisor manages entities and places inside
            // its own branch, and the service re-resolves that branch on every
            // write. Either permission yields the button; neither yields
            // authority over anybody else's records.
            'can_create_entity' => $canEntities,
            'can_update_entity' => $canEntities,
            'can_deactivate_entity' => $canEntities,
            'can_create_distribution_place' => $canPlaces,
            'can_update_distribution_place' => $canPlaces,
            'can_deactivate_distribution_place' => $canPlaces,
            'can_manage_user_grants' => $can(PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE),
            // Deciding which Places an Entity may route to is place
            // administration, which is why it reuses `$canPlaces` rather than
            // inventing a permission nobody has been granted yet.
            'can_manage_place_assignments' => $canPlaces,
            // Telegram routing administration is its own responsibility. It
            // happens to act on the same classification record, but a hierarchy
            // manager does not inherit it and an intake administrator does not
            // inherit scope-grant administration.
            'can_manage_group' => $canExplicit(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            'can_manage_senders' => $canExplicit(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            'can_manage_supervisors' => $canExplicit(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            'can_manage_operators' => $canExplicit(PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE),
            'can_view_history' => $can(PlatformPermissionService::ACCOUNTS_VIEW),
        ];
    }

    private function isLevel(string $level): bool
    {
        return in_array($level, MasterDataQueryService::LEVELS, true);
    }

    private function actor(Request $request): User
    {
        return User::query()->findOrFail($request->user()?->id);
    }

    /**
     * May this caller read the hierarchy administration surface?
     *
     * The hierarchy names themselves are not confidential — the picker endpoints
     * already expose them to any account viewer, and a read-only role is meant
     * to see the structure. The two confidential parts of the payload, the
     * scope-grant holders and the Telegram routing configuration, are gated
     * separately in show().
     */
    /**
     * The classification this actor is confined to, or null for "any".
     *
     * An actor holding a global manage permission is not confined here —
     * global visibility of the hierarchy is a decision the existing rules
     * already make. What this catches is the scoped manager: a classification
     * supervisor whose authority comes from an own-classification permission,
     * whose branch is resolved from its own assignment and never from the
     * request.
     *
     * An assignment that is missing, duplicated, at the wrong level or pointing
     * at a deactivated record resolves to null, which would read here as "any".
     * It becomes an impossible id instead, so a scoped actor with a broken
     * assignment sees nothing rather than everything.
     */
    /** Whether the record is currently reachable from this Classification. */
    private function recordBelongsToClassification(string $level, Model $record, int $classificationId): bool
    {
        return match ($level) {
            'classifications' => (int) $record->getKey() === $classificationId,
            'entities' => (int) $record->classification_id === $classificationId,
            default => $record->entityAssignments->contains(
                fn (EntityDistributionPlaceAssignment $assignment): bool => $assignment->is_active
                    && (int) $assignment->entity?->classification_id === $classificationId,
            ),
        };
    }

    private function boundClassificationId(Request $request): ?int
    {
        $actor = User::query()->find($request->user()?->id);
        if ($actor === null || $actor->isDisabled()) {
            return 0;
        }

        $global = $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE)
            || $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE)
            || $this->scopeModes->isUnrestricted($actor);
        if ($global) {
            return null;
        }

        $scoped = $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_ENTITIES_MANAGE_OWN)
            || $this->permissions->allows($actor, PlatformPermissionService::MASTER_DATA_PLACES_MANAGE_OWN);
        if (! $scoped) {
            return null;
        }

        return $this->assignments->classificationIdFor($actor) ?? 0;
    }

    private function canView(Request $request): bool
    {
        $actor = User::query()->find($request->user()?->id);

        return $actor !== null
            && ! $actor->isDisabled()
            && $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_VIEW);
    }

    /** Telegram routing administration — an explicit grant, matching the service. */
    private function canManageIntake(Request $request): bool
    {
        $actor = User::query()->find($request->user()?->id);

        return $actor !== null
            && ! $actor->isDisabled()
            && $this->permissions->hasExplicitPermission($actor, PlatformPermissionService::MASTER_DATA_CLASSIFICATIONS_MANAGE);
    }

    private function canManageGrants(Request $request): bool
    {
        $actor = User::query()->find($request->user()?->id);

        return $actor !== null
            && $this->permissions->allows($actor, PlatformPermissionService::ACCOUNTS_SCOPE_GRANTS_MANAGE);
    }

    private function fail(string $code, ?int $status = null): JsonResponse
    {
        return response()->json(['code' => $code], $status ?? self::ERROR_STATUS[$code] ?? 422);
    }
}
