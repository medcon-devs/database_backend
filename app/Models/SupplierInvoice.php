<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SupplierInvoice extends Model
{
    public const STATUS_UNPAID = 'unpaid';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    protected $guarded = [];

    protected $casts = ['invoice_date' => 'date:Y-m-d', 'due_date' => 'date:Y-m-d', 'paid_at' => 'date:Y-m-d', 'amount' => 'decimal:2'];

    public function files()
    {
        return $this->hasMany(SupplierInvoiceFile::class)->orderBy('id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    /** What the screen shows: an unpaid invoice past its due date is "overdue". */
    public function displayStatus(): string
    {
        if ($this->status === self::STATUS_UNPAID && $this->due_date && $this->due_date->lt(today())) {
            return 'overdue';
        }

        return $this->status;
    }
}
