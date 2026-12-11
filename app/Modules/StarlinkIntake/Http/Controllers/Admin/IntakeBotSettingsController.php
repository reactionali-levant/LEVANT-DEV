<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkIntake\Exceptions\ActivationSettingsException;
use App\Modules\StarlinkIntake\Http\Requests\UpdateActivationDestinationsRequest;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Services\ActivationSettingsService;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class IntakeBotSettingsController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ActivationSettingsService $activationSettings,
    ) {}

    public function index(): JsonResponse
    {
        return response()->json([
            'admins' => IntakeBotAdmin::orderByDesc('id')->get()->map(fn (IntakeBotAdmin $admin): array => $this->payload($admin))->values(),
        ]);
    }

    public function destinations(): JsonResponse
    {
        return response()->json(['destinations' => $this->destinationPayload($this->activationSettings->get())]);
    }

    public function updateDestinations(UpdateActivationDestinationsRequest $request): JsonResponse
    {
        try {
            $settings = $this->activationSettings->update($request->user(), $request->validated());
        } catch (ActivationSettingsException $e) {
            $status = $e->getMessage() === 'forbidden' ? 403 : 422;

            return response()->json(['message' => 'تعذر حفظ وجهات التفعيل.', 'code' => $e->getMessage()], $status);
        }

        return response()->json(['destinations' => $this->destinationPayload($settings)]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        if (IntakeBotAdmin::where('telegram_id', $data['telegram_id'])->exists()) {
            return response()->json(['message' => 'Bot admin exists.', 'code' => 'intake_bot_admin_exists'], 422);
        }

        $admin = IntakeBotAdmin::create($data + ['added_by_user_id' => $request->user()->id]);
        $this->audit->success('starlink-intake', 'intake.bot_admin.added', $request->user(), [
            'bot_admin_id' => $admin->id,
            'telegram_id' => $admin->telegram_id,
        ]);

        return response()->json(['admin' => $this->payload($admin)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $admin = IntakeBotAdmin::findOrFail($id);
        $data = $request->validate($this->rules(required: false));
        $admin->fill($data)->save();
        $this->audit->success('starlink-intake', 'intake.bot_admin.updated', $request->user(), [
            'bot_admin_id' => $admin->id,
            'is_active' => $admin->is_active,
        ]);

        return response()->json(['admin' => $this->payload($admin)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $admin = IntakeBotAdmin::findOrFail($id);
        $admin->forceFill(['is_active' => false])->save();
        $this->audit->success('starlink-intake', 'intake.bot_admin.disabled', $request->user(), [
            'bot_admin_id' => $admin->id,
        ]);

        return response()->json(['admin' => $this->payload($admin)]);
    }

    /** @return array<string,mixed> */
    private function rules(bool $required = true): array
    {
        $base = $required ? 'required' : 'sometimes';

        return [
            'telegram_id' => [$base, 'string', 'max:32', 'regex:/^\d+$/'],
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'is_active' => ['sometimes', 'boolean'],
            'can_receive_unauthorized' => ['sometimes', 'boolean'],
            'can_receive_operational_alerts' => ['sometimes', 'boolean'],
            'can_manage_senders' => ['sometimes', 'boolean'],
            'can_manage_operators' => ['sometimes', 'boolean'],
            'can_manage_parties' => ['sometimes', 'boolean'],
            'can_manage_groups' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string,mixed> */
    private function payload(IntakeBotAdmin $admin): array
    {
        return [
            'id' => $admin->id,
            'telegram_id' => $admin->telegram_id,
            'name' => $admin->name,
            'is_active' => $admin->is_active,
            'can_receive_unauthorized' => $admin->can_receive_unauthorized,
            'can_receive_operational_alerts' => $admin->can_receive_operational_alerts,
            'can_manage_senders' => $admin->can_manage_senders,
            'can_manage_operators' => $admin->can_manage_operators,
            'can_manage_parties' => $admin->can_manage_parties,
            'can_manage_groups' => $admin->can_manage_groups,
            'created_at' => $admin->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string,mixed> */
    private function destinationPayload(IntakeBotSetting $settings): array
    {
        return [
            'activation_group_chat_id' => $settings->activation_group_chat_id,
            'activation_group_topic_id' => $settings->activation_group_topic_id,
            'billing_group_chat_id' => $settings->billing_group_chat_id,
            'billing_group_topic_id' => $settings->billing_group_topic_id,
            'data_entry_group_topic_id' => $settings->data_entry_group_topic_id,
        ];
    }
}
