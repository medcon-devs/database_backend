<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;

class SuppliersTemplateExport implements FromArray, ShouldAutoSize, WithHeadings
{
    public function headings(): array
    {
        return SuppliersExport::HEADINGS;
    }

    public function array(): array
    {
        return [['Catering', 'Example Catering LLC', 'Sara Ali', '+971 50 000 0000', 'sara@example.com', 'United Arab Emirates']];
    }
}
