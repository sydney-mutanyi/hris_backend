<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'code', 'description', 'parent_id', 'head_employee_id'])]
class Department extends Model
{
    use HasFactory;

    protected $attributes = ['is_active' => true, 'description' => null, 'parent_id' => null, 'head_employee_id' => null];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function head(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'head_employee_id');
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }

    /**
     * The given departments and everything beneath them.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public static function withDescendants(array $ids): array
    {
        $children = self::query()->pluck('parent_id', 'id')->all();
        $found = array_fill_keys($ids, true);

        do {
            $added = false;
            foreach ($children as $id => $parent) {
                if ($parent !== null && isset($found[$parent]) && ! isset($found[$id])) {
                    $found[$id] = $added = true;
                }
            }
        } while ($added);

        return array_keys($found);
    }
}
