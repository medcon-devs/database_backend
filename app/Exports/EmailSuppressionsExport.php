<?php

namespace App\Exports;

use App\Models\EmailSuppression;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class EmailSuppressionsExport implements FromQuery, WithHeadings, WithMapping
{
    public function __construct(private $query) {}

    public function query()
    {
        return $this->query;
    }

    public function headings(): array
    {
        return ['Email', 'Reason', 'Note', 'Campaign ID', 'Added at'];
    }

    /** @param  EmailSuppression  $row */
    public function map($row): array
    {
        return [$row->email, $row->reason, $row->note, $row->email_campaign_id, $row->created_at?->timezone('Asia/Dubai')->format('Y-m-d H:i')];
    }
}
