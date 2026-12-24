<?php

declare(strict_types=1);

namespace Laraplate\SAO\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laraplate\Core\Contracts\IsPartOfParent;
use Laraplate\Core\Overrides\Model;
use Laraplate\SAO\Database\Factories\FixPresenceFactory;
use Laraplate\SAO\Enums\SAOTables;
use Override;

/**
 * Whether one environment, running one commit, contains one fix: a fixing
 * {@see ChangeRef}'s `commit_sha` against the environment's `current_commit` as
 * it was when asked (`deployed_commit`). The answer never changes for a given
 * commit, so it is computed once per (change ref, environment, deployed commit);
 * a new deployed commit adds a row and keeps the earlier ones.
 *
 * `contained` is null when the VCS could not tell; such a row is asked again on
 * the next check and never stands for "not contained".
 *
 * @property int $id
 * @property int $change_ref_id
 * @property int $environment_id
 * @property string $deployed_commit The environment commit the answer is about
 * @property bool|null $contained Whether the deployed commit contains the fix commit; null when the VCS could not tell, retried
 * @property \Carbon\CarbonImmutable $checked_at When the VCS was last asked
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 */
final class FixPresence extends Model implements IsPartOfParent
{
    /**
     * @var list<string>
     */
    #[Override]
    protected $fillable = [
        'change_ref_id',
        'environment_id',
        'deployed_commit',
        'contained',
        'checked_at',
    ];

    /**
     * @var string
     */
    #[Override]
    protected $table = SAOTables::FixPresences->value;

    /**
     * The relation to the record this one only exists inside, whose visibility it inherits.
     */
    #[Override]
    public function parentRelation(): string
    {
        return 'changeRef';
    }

    /**
     * @return BelongsTo<ChangeRef, $this>
     */
    public function changeRef(): BelongsTo
    {
        return $this->belongsTo(ChangeRef::class);
    }

    /**
     * @return BelongsTo<Environment, $this>
     */
    public function environment(): BelongsTo
    {
        return $this->belongsTo(Environment::class);
    }

    /**
     * @return Factory<FixPresence>
     */
    protected static function newFactory(): Factory
    {
        return FixPresenceFactory::new();
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'change_ref_id' => 'integer',
            'environment_id' => 'integer',
            'contained' => 'boolean',
            'checked_at' => 'datetime',
        ];
    }
}
