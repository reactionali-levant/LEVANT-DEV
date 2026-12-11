<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Analytics;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which requests one person's analytics may count.
 *
 * Built by `RequestAnalyticsScopeResolver` from the same server-side facts the
 * Request Center's views are built from, and applied to every request query
 * the dashboard runs — so an aggregate can never cover a row the person could
 * not open on that page.
 *
 * The resolver fills exactly ONE of the three shapes — global, a set of
 * Classifications, or the requests one person filed — by identity precedence.
 * `apply()` stays general so it can never widen a shape it was not given.
 */
final readonly class RequestAnalyticsScope
{
    public const KIND_GLOBAL = 'global';

    public const KIND_CLASSIFICATIONS = 'classifications';

    public const KIND_OWN = 'own';

    /**
     * @param  list<int>  $classificationIds  every request filed into these
     * @param  User|null  $filer  every request this person filed
     * @param  int|null  $supervisedClassificationId  the one Classification whose approvals this person decides
     * @param  int|null  $operatorUserId  set when this person holds an active Operator assignment
     */
    public function __construct(
        public bool $global,
        public array $classificationIds = [],
        public ?User $filer = null,
        public bool $includesApprovals = false,
        public ?int $supervisedClassificationId = null,
        public ?int $operatorUserId = null,
    ) {}

    public function kind(): string
    {
        if ($this->global) {
            return self::KIND_GLOBAL;
        }

        return $this->classificationIds !== [] ? self::KIND_CLASSIFICATIONS : self::KIND_OWN;
    }

    /**
     * @param  Builder<IntakeSubmission>  $query
     * @return Builder<IntakeSubmission>
     */
    public function apply(Builder $query): Builder
    {
        if ($this->global) {
            return $query;
        }

        if ($this->classificationIds === [] && $this->filer === null) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where(function (Builder $inner): void {
            if ($this->classificationIds !== []) {
                $inner->orWhereIn($inner->qualifyColumn('classification_id'), $this->classificationIds);
            }
            if ($this->filer !== null) {
                $filer = $this->filer;
                $inner->orWhere(fn (Builder $own) => $own->filedBy($filer));
            }
        });
    }
}
