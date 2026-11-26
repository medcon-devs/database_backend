<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierInvoiceFile extends Model
{
    protected $guarded = [];

    protected $hidden = ['file_path'];

    public function invoice()
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }
}
