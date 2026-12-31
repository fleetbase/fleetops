<?php

namespace Fleetbase\FleetOps\Imports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class VehicleExport implements ToCollection, WithHeadingRow
{
    /**
     * @return void
     */
    public function collection(Collection $rows): void
    {
        return;
    }
}
