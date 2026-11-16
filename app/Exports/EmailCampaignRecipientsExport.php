<?php

namespace App\Exports;

use App\Models\EmailCampaignRecipient;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class EmailCampaignRecipientsExport implements FromQuery, WithHeadings, WithMapping
{
    public function __construct(private $query) {}

    public function query()
    {
        return $this->query;
    }

    public function headings(): array
    {
        return ['Email', 'First name', 'Last name', 'Contact ID', 'Status', 'Sent at', 'Delivered at', 'Opened at', 'Opens', 'Clicked at', 'Clicks', 'Bounced at', 'Bounce type', 'Unsubscribed at', 'Error'];
    }

    /** @param  EmailCampaignRecipient  $row */
    public function map($row): array
    {
        $date = fn ($value) => $value?->timezone('Asia/Dubai')->format('Y-m-d H:i');

        return [
            $row->email, $row->firstname, $row->lastname, $row->csv_data_id, $row->status,
            $date($row->sent_at), $date($row->delivered_at), $date($row->opened_at), $row->open_count,
            $date($row->clicked_at), $row->click_count, $date($row->bounced_at), $row->bounce_type,
            $date($row->unsubscribed_at), $row->error_message,
        ];
    }
}
