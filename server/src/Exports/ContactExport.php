<?php

namespace Fleetbase\FleetOps\Exports;

use Fleetbase\FleetOps\Models\Contact;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class ContactExport implements FromCollection, WithHeadings, WithMapping, WithColumnFormatting, ShouldAutoSize
{
    protected array $selections = [];

    /** `customer` exports customers, `contact` everyone who is not one; without it, every contact. */
    protected ?string $type = null;

    public function __construct(array $selections = [], ?string $type = null)
    {
        $this->selections = $selections;
        $this->type       = $type;
    }

    public function map($contact): array
    {
        return [
            $contact->public_id,
            $contact->internal_id,
            $contact->name,
            $contact->title,
            $contact->type,
            $contact->address,
            $contact->email,
            $contact->phone,
            $contact->created_at,
            $contact->updated_at,
        ];
    }

    public function headings(): array
    {
        return [
            'ID',
            'Internal ID',
            'Name',
            'Title',
            'Type',
            'Address',
            'Email',
            'Phone',
            'Date Created',
            'Date Updated',
        ];
    }

    public function columnFormats(): array
    {
        return [
            'H' => '+#',
            'I' => NumberFormat::FORMAT_DATE_DDMMYYYY,
            'J' => NumberFormat::FORMAT_DATE_DDMMYYYY,
        ];
    }

    /**
     * @return \Illuminate\Support\Collection
     */
    public function collection(): \Illuminate\Support\Enumerable
    {
        if ($this->selections) {
            return Contact::where('company_uuid', session('company'))->whereIn('uuid', $this->selections)->with(['place'])->get();
        }

        return Contact::where('company_uuid', session('company'))
            ->when($this->type === 'customer', fn ($query) => $query->where('type', 'customer'))
            ->when($this->type === 'contact', fn ($query) => Contact::excludeCustomers($query))
            ->with(['place'])
            ->get();
    }
}
