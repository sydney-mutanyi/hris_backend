<?php

namespace App\Models;

use App\Models\Concerns\HasReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** Reusable contract wording. The text itself lives in its versions. */
class ContractTemplate extends Model
{
    use HasReference;

    public const REFERENCE_PREFIX = 'TPL';

    protected $fillable = ['name', 'contract_type'];

    protected $attributes = ['contract_type' => null, 'retired_at' => null];

    protected function casts(): array
    {
        return ['retired_at' => 'datetime'];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(ContractTemplateVersion::class)->orderByDesc('version');
    }

    public function latest(): HasOne
    {
        return $this->hasOne(ContractTemplateVersion::class)->ofMany('version', 'max');
    }

    /** The version contracts may be prepared from. */
    public function approved(): HasOne
    {
        return $this->hasOne(ContractTemplateVersion::class)->where('status', 'approved');
    }

    public function suits(string $contractType): bool
    {
        return $this->contract_type === null || $this->contract_type === $contractType;
    }
}
