<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncement;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncementDelivery;
use App\Modules\StarlinkIntake\Models\IntakeAnnouncementRun;
use App\Modules\StarlinkIntake\Services\Announcements\AnnouncementAudienceResolver;
use App\Modules\StarlinkIntake\Services\IntakeAnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * «الإعلانات العامة»: the admin group (`admin` middleware) for every route,
 * fresh 2FA for every write; what an announcement may reach is decided in
 * `AnnouncementAudienceResolver`, from the actor's own scope, on every preview,
 * save and send.
 */
final class IntakeAnnouncementController extends Controller
{
    /** How each refusal reads on the wire. */
    private const ERROR_STATUS = [
        'invalid_announcement_text' => 422,
        'invalid_audience' => 422,
        'audience_empty' => 422,
        'audience_outside_scope' => 403,
        'run_in_progress' => 409,
    ];

    /** The named-people selector answers this many at most. */
    private const ELIGIBLE_LIMIT = 25;

    public function __construct(
        private readonly IntakeAnnouncementService $announcements,
        private readonly AnnouncementAudienceResolver $audiences,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->announcements->list();

        return response()->json([
            'items' => collect($page->items())->map(fn (IntakeAnnouncement $announcement): array => $this->announcementPayload($announcement))->values(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            // The Classifications the audience builder may offer this person.
            'audience_options' => [
                'classifications' => $this->audiences->offeredClassifications($this->actor($request)),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'text' => ['required', 'string', 'max:'.IntakeAnnouncementService::MAX_TEXT_LENGTH],
            'audience' => ['sometimes', 'array'],
        ]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'announcement' => $this->announcementPayload(
                $this->announcements->createDraft($this->actor($request), $data['text'], $data['audience'] ?? null),
            ),
        ], 201));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'text' => ['sometimes', 'string', 'max:'.IntakeAnnouncementService::MAX_TEXT_LENGTH],
            'audience' => ['sometimes', 'array'],
        ]);
        $announcement = IntakeAnnouncement::findOrFail($id);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'announcement' => $this->announcementPayload($this->announcements->update(
                $this->actor($request), $announcement, $data['text'] ?? null, $data['audience'] ?? null,
            )),
        ]));
    }

    /** Counts only: how many, of which kind, and how many cannot be reached. */
    public function preview(Request $request): JsonResponse
    {
        $data = $request->validate(['audience' => ['required', 'array']]);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'preview' => $this->announcements->preview($this->actor($request), $data['audience']),
        ]));
    }

    /** People who could be named in an audience (`AnnouncementAudienceResolver::nameablePeople()`), at most 25. */
    public function eligibleUsers(Request $request): JsonResponse
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:120']]);

        return response()->json($this->audiences->nameablePeople($this->actor($request), $data['search'], self::ELIGIBLE_LIMIT));
    }

    public function sendTest(Request $request, int $id): JsonResponse
    {
        $announcement = IntakeAnnouncement::findOrFail($id);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'run' => $this->runPayload($this->announcements->sendTest($announcement, $this->actor($request))),
        ]));
    }

    /** Send, or send again: a new run to the saved audience as it resolves now. */
    public function startRun(Request $request, int $id): JsonResponse
    {
        $announcement = IntakeAnnouncement::findOrFail($id);

        return $this->attempt(fn (): JsonResponse => response()->json([
            'run' => $this->runPayload($this->announcements->send($this->actor($request), $announcement)),
        ], 201));
    }

    public function runs(int $id): JsonResponse
    {
        $announcement = IntakeAnnouncement::findOrFail($id);

        return response()->json([
            'announcement' => $this->announcementPayload($announcement),
            'runs' => $announcement->runs()->with('starter')->get()
                ->map(fn (IntakeAnnouncementRun $run): array => $this->runPayload($run))->values(),
        ]);
    }

    /** One run's deliveries — the latest run when none is named; `problems_only` keeps the failed and skipped. */
    public function deliveries(Request $request, int $id): JsonResponse
    {
        $announcement = IntakeAnnouncement::findOrFail($id);
        $data = $request->validate(['run_id' => ['sometimes', 'integer'], 'problems_only' => ['sometimes', 'boolean']]);
        $run = $announcement->runs()
            ->when(isset($data['run_id']), fn ($q) => $q->whereKey($data['run_id']))
            ->first();
        if ($run === null) {
            return response()->json(['code' => 'not_found', 'message' => __('platform.intake.announcement_run_not_found')], 404);
        }
        $deliveries = $run->deliveries()
            ->when((bool) ($data['problems_only'] ?? false), fn ($q) => $q->whereIn('status', [
                IntakeAnnouncementDelivery::STATUS_FAILED, IntakeAnnouncementDelivery::STATUS_SKIPPED,
            ]))
            ->orderByDesc('id')
            ->paginate(100);

        return response()->json([
            'announcement' => $this->announcementPayload($announcement),
            'run' => $this->runPayload($run),
            'items' => collect($deliveries->items())->map(fn (IntakeAnnouncementDelivery $delivery): array => $this->deliveryPayload($delivery))->values(),
            'page' => $deliveries->currentPage(),
            'last_page' => $deliveries->lastPage(),
            'total' => $deliveries->total(),
        ]);
    }

    /** @param callable(): JsonResponse $action */
    private function attempt(callable $action): JsonResponse
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            $code = $e->getMessage();
            if (! array_key_exists($code, self::ERROR_STATUS)) {
                throw $e;
            }

            return response()->json(['code' => $code, 'message' => __('platform.intake.'.$code)], self::ERROR_STATUS[$code]);
        }
    }

    private function actor(Request $request): User
    {
        return User::query()->findOrFail($request->user()?->id);
    }

    /** @return array<string,mixed> */
    private function announcementPayload(IntakeAnnouncement $announcement): array
    {
        $latest = $announcement->runs()->where('kind', IntakeAnnouncementRun::KIND_SEND)->first();
        $audience = $this->announcements->definitionOf($announcement)->toArray();

        return [
            'id' => $announcement->id,
            'created_by_user_id' => $announcement->created_by_user_id,
            'created_by_name' => $announcement->creator?->name,
            'text' => $announcement->text,
            'audience' => $audience,
            // Names only, so the builder can show who was named; no chat, no email.
            'named_users' => $audience['user_ids'] === [] ? [] : User::query()->whereIn('id', $audience['user_ids'])->orderBy('name')->get(['id', 'name'])
                ->map(static fn (User $u): array => ['id' => (int) $u->id, 'name' => (string) $u->name])->values()->all(),
            'runs_count' => (int) ($announcement->runs_count ?? $announcement->runs()->count()),
            'last_send' => $latest === null ? null : $this->runPayload($latest),
            'created_at' => $announcement->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function runPayload(IntakeAnnouncementRun $run): array
    {
        return [
            'id' => $run->id,
            'kind' => $run->kind,
            'status' => $run->status,
            'started_by_name' => $run->starter?->name,
            'recipient_count' => $run->recipient_count,
            'sent_count' => $run->sent_count,
            'failed_count' => $run->failed_count,
            'skipped_count' => $run->skipped_count,
            'started_at' => $run->started_at?->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }

    /**
     * Which recipient and what happened — not their chat, and not Telegram's
     * own error text: the page words the outcome from `error_code`, and a
     * chat id is the person's, not the history's.
     *
     * @return array<string,mixed>
     */
    private function deliveryPayload(IntakeAnnouncementDelivery $delivery): array
    {
        return [
            'id' => $delivery->id,
            'run_id' => $delivery->run_id,
            'recipient_type' => $delivery->recipient_type,
            'recipient_id' => $delivery->recipient_id,
            'status' => $delivery->status,
            'error_code' => $delivery->error_code,
            'attempted_at' => $delivery->attempted_at?->toIso8601String(),
        ];
    }
}
