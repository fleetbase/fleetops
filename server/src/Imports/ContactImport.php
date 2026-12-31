<?php

namespace Fleetbase\FleetOps\Imports;

use Fleetbase\FleetOps\Models\Contact;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class ContactImport implements ToCollection, WithHeadingRow
{
    /**
     * Counter for successfully imported rows.
     */
    public int $imported = 0;

    /**
     * @param string $type The type each imported row is created with: `contact` or `customer`
     */
    public function __construct(protected string $type = 'contact')
    {
    }

    /**
     * @return Collection
     */
    public function collection(Collection $rows): void
    {
        foreach ($rows as $row) {
            if ($row instanceof Collection) {
                $row = array_filter($row->toArray());
            }

            if (empty($row)) {
                continue;
            }

            $this->createFromImport($row);
            $this->imported++;
        }
    }

    protected function createFromImport(array $row): void
    {
        Contact::createFromImport($row, true, $this->type);
    }
}
