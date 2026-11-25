<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Supplier extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'service', 'company', 'contact_person', 'contact_number', 'email', 'country', 'status',
        'microsoft_tenant_id', 'created_by', 'updated_by', 'archived_at', 'archived_by',
    ];

    protected $casts = ['archived_at' => 'datetime'];

    public function invoices()
    {
        return $this->hasMany(SupplierInvoice::class);
    }

    public function scopeForTenant(Builder $query, ?string $tenantId): Builder
    {
        return $tenantId === null
            ? $query->whereNull('microsoft_tenant_id')
            : $query->where('microsoft_tenant_id', $tenantId);
    }
}
