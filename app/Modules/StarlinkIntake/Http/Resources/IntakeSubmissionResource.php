<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Resources;

use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin IntakeSubmission */
final class IntakeSubmissionResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'command' => $this->command,
            'identifier_type' => $this->identifier_type,
            'identifier_value' => $this->identifier_value,
            'holder_name' => $this->holder_name,
            'book_number' => BookNumber::of($this->resource)->projection(),
            'customer_party' => $this->customer_party,
            'entity' => $this->entityName(),
            'distribution_place' => $this->distribution_place,
            'classification_name_snapshot' => $this->party_name_snapshot,
            // Canonical hierarchy names, or the historical text with
            // `resolved: false` for submissions filed before it existed.
            'hierarchy' => $this->resource->hierarchySnapshot(),
            'package' => $this->package ?: (is_array($this->payload) ? ($this->payload['package'] ?? null) : null),
            'activation_workflow_status' => $this->activeActivationJob?->status?->value,
            'device_type' => $this->device_type,
            'sender_telegram_id' => $this->sender_telegram_id,
            'sender_label' => $this->sender_label,
            'owner_name' => $this->ownerOperator?->user?->name,
            'status' => $this->status,
            'approval_status' => $this->approval_status,
            'priority' => $this->priority,
            'priority_label' => $this->priorityLabel(),
            'approval_requested_at' => $this->approval_requested_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'approved_by_operator_id' => $this->approved_by_operator_id,
            'approved_by_operator_name' => $this->approvedByOperator?->user?->name,
            'approved_by_supervisor_id' => $this->approved_by_supervisor_id,
            'approved_by_supervisor_name' => $this->approvedBySupervisor?->name,
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejected_by_operator_id' => $this->rejected_by_operator_id,
            'rejected_by_operator_name' => $this->rejectedByOperator?->user?->name,
            'rejected_by_supervisor_id' => $this->rejected_by_supervisor_id,
            'rejected_by_supervisor_name' => $this->rejectedBySupervisor?->name,
            'rejection_reason' => $this->rejection_reason,
            'note' => $this->note,
            'payload' => $this->payload,
            'status_updated_at' => $this->status_updated_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    private function priorityLabel(): string
    {
        return match ($this->priority) {
            'critical' => 'عاجل جداً',
            'urgent' => 'عاجل',
            'high' => 'مرتفع',
            'normal' => 'عادي',
            'low' => 'منخفض',
            default => '—',
        };
    }
}
