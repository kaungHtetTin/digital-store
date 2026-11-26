<?php

namespace App\Models;

use Database\Factories\SupplierProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SupplierProduct extends Model
{
    /** @use HasFactory<SupplierProductFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    protected $hidden = ['catalog_snapshot'];

    protected function casts(): array
    {
        return ['requirements' => 'array', 'catalog_snapshot' => 'encrypted:array', 'synced_at' => 'datetime'];
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }
}
