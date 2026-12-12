<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UtilityRate extends Model
{
    public const DEFAULTS = ['electricity' => 3500, 'water' => 12000];

    protected $fillable = ['category', 'last_index', 'unit_price'];

    protected function casts(): array
    {
        return ['last_index' => 'integer', 'unit_price' => 'decimal:2'];
    }

    public static function forCategory(string $category): self
    {
        return static::firstOrCreate(
            ['category' => $category],
            ['last_index' => 0, 'unit_price' => self::DEFAULTS[$category] ?? 0]
        );
    }

    /** [category => ['last_index' => n, 'unit_price' => n]] cho form. */
    public static function allForForm(): array
    {
        return collect(array_keys(self::DEFAULTS))
            ->mapWithKeys(fn (string $category) => [$category => [
                'last_index' => (int) static::forCategory($category)->last_index,
                'unit_price' => (float) static::forCategory($category)->unit_price,
            ]])->all();
    }
}
