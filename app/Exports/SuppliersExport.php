<?php

namespace App\Exports;

use App\Models\Supplier;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;

/** The first six columns are the same ones the importer reads, so an export can be edited and imported back. */
/** Every value is written as text, so a name like "=HYPERLINK(...)" can never run as a formula in Excel. */
class SuppliersExport extends StringValueBinder implements FromQuery, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithMapping
{
    public const HEADINGS = ['Service', 'Company', 'Contact Person', 'Contact No.', 'Email address', 'Country'];

    public function __construct(private $query) {}

    public function query()
    {
        return $this->query;
    }

    public function headings(): array
    {
        return [...self::HEADINGS, 'Status', 'Updated at'];
    }

    /** @param  Supplier  $row */
    public function map($row): array
    {
        return [
            $row->service, $row->company, $row->contact_person, $row->contact_number, $row->email, $row->country,
            $row->status, $row->updated_at?->timezone('Asia/Dubai')->format('Y-m-d H:i'),
        ];
    }
}
