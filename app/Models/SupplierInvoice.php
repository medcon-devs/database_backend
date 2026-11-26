<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierInvoice extends Model
{
    /** Clients an invoice can be charged to (the list is shown as a dropdown). */
    public const CLIENTS = ['SAJA', 'NOVO', 'Lilly'];

    protected $guarded = [];

    protected $casts = ['invoice_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'amount' => 'decimal:2'];

    public function files()
    {
        return $this->hasMany(SupplierInvoiceFile::class)->orderBy('id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }
}
