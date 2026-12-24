<?php

declare(strict_types=1);

namespace Laraplate\SAO\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Overrides\Model;
use Laraplate\SAO\Database\Factories\ChangeRefFactory;
use Laraplate\SAO\Enums\ChangeRefRelation;
use Laraplate\SAO\Enums\ChangeRefType;
use Laraplate\SAO\Enums\SAOTables;
use Laraplate\SAO\Jobs\CheckFixPresenceJob;
use Override;

/**
 * The link between a code artefact — a commit, pull request or tag — and a
 * ticket, recording the source that produced it. It is the raw material of
 * code-to-work correlation (commit → ticket) built in phase 6.
 *
 * @property int $id
 * @property int $ticket_id
 * @property ChangeRefType $type
 * @property ChangeRefRelation $relation Whether the change resolves (fixes) or only mentions the ticket
 * @property string $identifier Commit sha, PR number/key, or tag name
 * @property string|null $url
 * @property string|null $source The connection/driver key that produced the reference
 * @property \Carbon\CarbonImmutable|null $merged_at When a pull_request reference was merged; null otherwise
 * @property string|null $base_ref A pull request base branch/sha, for comparing its changed files
 * @property string|null $head_ref A pull request head branch/sha
 * @property string|null $commit_sha The commit an environment can contain to carry this change: a commit's own sha, a merged pull request's merge commit
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 */
final class ChangeRef extends Model implements IsPartOfParent
{
    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'ticket_id',
        'type',
        'relation',
        'identifier',
        'url',
        'source',
        'merged_at',
        'base_ref',
        'head_ref',
        'commit_sha',
    ];

    /**
     * @var string
     */
    #[Override]
    protected $table = SAOTables::ChangeRefs->value;

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'ticket';
    }

    /**
     * @return BelongsTo<Ticket, $this>
     */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /**
     * Whether this reference is a merged pull request.
     */
    public function isMergedPullRequest(): bool
    {
        return $this->type === ChangeRefType::PullRequest && $this->merged_at !== null;
    }

    /**
     * A fix that gains a commit (recorded with one, given a new one, or upgraded
     * from a mention) queues a check of which environments contain it. Queued after
     * commit, so a rolled-back write queues nothing. `created`/`updated` rather than
     * `saved`, because they fire only when a row was written.
     */
    #[Override]
    protected static function booted(): void
    {
        parent::booted();

        self::created(static function (ChangeRef $changeRef): void {
            if ($changeRef->isFixWithCommit()) {
                $changeRef->queueFixPresenceCheck();
            }
        });

        self::updated(static function (ChangeRef $changeRef): void {
            if ($changeRef->isFixWithCommit() && ($changeRef->wasChanged('commit_sha') || $changeRef->wasChanged('relation'))) {
                $changeRef->queueFixPresenceCheck();
            }
        });
    }

    /**
     * @return Factory<ChangeRef>
     */
    protected static function newFactory(): Factory
    {
        return ChangeRefFactory::new();
    }

    /**
     * Merged pull-request references only.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function mergedPullRequests(Builder $query): Builder
    {
        return $query
            ->where('type', ChangeRefType::PullRequest->value)
            ->whereNotNull('merged_at');
    }

    /**
     * References that claim to resolve the ticket — the only ones that count as
     * fix evidence. Mentions are excluded.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function fixes(Builder $query): Builder
    {
        return $query->where('relation', ChangeRefRelation::Fixes->value);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'ticket_id' => 'integer',
            'type' => ChangeRefType::class,
            'relation' => ChangeRefRelation::class,
            'merged_at' => 'datetime',
        ];
    }

    private function isFixWithCommit(): bool
    {
        return $this->relation === ChangeRefRelation::Fixes && $this->commit_sha !== null && $this->commit_sha !== '';
    }

    private function queueFixPresenceCheck(): void
    {
        $id = $this->id;

        $this->getConnection()->afterCommit(static function () use ($id): void {
            dispatch(CheckFixPresenceJob::forChangeRef($id));
        });
    }
}
