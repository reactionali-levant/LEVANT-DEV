<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

/** Outcome of handling one wizard answer. */
final class StepResult
{
    /**
     * @param  array<string,mixed>  $patch  fields to merge into the conversation
     * @param  array<string,mixed>  $attributes  final submission attributes when finished
     */
    /**
     * @param  array<string,mixed>  $patch  fields to merge into the conversation
     * @param  array<string,mixed>  $attributes  final submission attributes when finished
     * @param  ?string  $reasonCode  why a refusal happened, for the log only.
     *                               Set it when the cause is the estate rather
     *                               than the answer — a mistyped account number
     *                               explains itself in the reply, an intake
     *                               service that is switched off does not, and
     *                               a production report of "the bot says it is
     *                               unavailable" arrived with nothing in the
     *                               log distinguishing the two. Never sent to
     *                               Telegram.
     */
    /**
     * @param  ?array<int,array<int,array<string,string>>>  $keyboard  buttons for
     *                                                                 this one prompt, when the step cannot
     *                                                                 answer that from its name alone.
     *                                                                 `IntakeBotService::keyboardForStep()`
     *                                                                 maps a step to a fixed keyboard, which
     *                                                                 is right for the package and priority
     *                                                                 questions and cannot work for the Entity
     *                                                                 one: its buttons depend on who is asking
     *                                                                 and on what their branches are called.
     *                                                                 Null keeps the step map in charge.
     */
    public function __construct(
        public readonly bool $failed = false,
        public readonly bool $finished = false,
        public readonly string $message = '',     // prompt (success) or error (failed)
        public readonly ?string $nextStep = null,
        public readonly array $patch = [],
        public readonly array $attributes = [],
        public readonly ?string $reasonCode = null,
        public readonly ?array $keyboard = null,
    ) {}
}
