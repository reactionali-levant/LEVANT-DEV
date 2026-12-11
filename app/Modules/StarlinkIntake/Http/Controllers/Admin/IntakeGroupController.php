<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkIntake\Http\Requests\StoreIntakeGroupRequest;
use App\Modules\StarlinkIntake\Http\Requests\UpdateIntakeGroupRequest;
use App\Modules\StarlinkIntake\Http\Resources\IntakeGroupResource;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin management for Telegram destination groups used by intake parties.
 * Writes are mounted behind auth + 2fa.verified + admin + 2fa.fresh:15.
 */
final class IntakeGroupController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'groups' => IntakeGroupResource::collection(
                IntakeGroup::orderByDesc('id')->get()
            ),
        ]);
    }

    public function store(StoreIntakeGroupRequest $request): JsonResponse
    {
        $data = $request->validated();

        $group = IntakeGroup::create([
            'name' => $data['name'],
            'telegram_chat_id' => $data['telegram_chat_id'],
            'thread_new_activation' => $data['thread_new_activation'] ?? null,
            'thread_fault' => $data['thread_fault'] ?? null,
            'thread_password_change' => $data['thread_password_change'] ?? null,
            'thread_violations' => $data['thread_violations'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'added_by_user_id' => $request->user()->id,
        ]);

        $this->audit->success('starlink-intake', 'intake.group.created', $request->user(), [
            'group_id' => $group->id,
            'is_active' => $group->is_active,
        ]);

        return response()->json(['group' => new IntakeGroupResource($group)], 201);
    }

    public function update(UpdateIntakeGroupRequest $request, int $id): JsonResponse
    {
        $group = IntakeGroup::find($id);
        if (! $group) {
            return $this->notFound();
        }

        $before = $group->only([
            'name', 'telegram_chat_id', 'thread_new_activation', 'thread_fault',
            'thread_password_change', 'thread_violations', 'is_active',
        ]);

        $group->fill($request->validated())->save();

        $this->audit->success('starlink-intake', 'intake.group.updated', $request->user(), [
            'group_id' => $group->id,
            'changed' => array_keys(array_diff_assoc($group->fresh()->only(array_keys($before)), $before)),
            'is_active' => $group->is_active,
        ]);

        return response()->json(['group' => new IntakeGroupResource($group->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $group = IntakeGroup::find($id);
        if (! $group) {
            return $this->notFound();
        }

        $group->forceFill(['is_active' => false])->save();

        $this->audit->success('starlink-intake', 'intake.group.disabled', $request->user(), [
            'group_id' => $group->id,
        ]);

        return response()->json(['group' => new IntakeGroupResource($group->fresh())]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'message' => __('platform.intake.group_not_found'),
            'code' => 'intake_group_not_found',
        ], 404);
    }
}
