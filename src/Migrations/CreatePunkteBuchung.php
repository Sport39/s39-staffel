<?php

namespace S39Staffel\Migrations;

use Plenty\Modules\Plugin\DataBase\Contracts\Migrate;
use S39Staffel\Models\PunkteBuchung;

class CreatePunkteBuchung
{
    public function run(Migrate $migrate)
    {
        $migrate->createTable(PunkteBuchung::class);
    }
}
