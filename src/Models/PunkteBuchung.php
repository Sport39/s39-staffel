<?php

namespace S39Staffel\Models;

use Plenty\Modules\Plugin\DataBase\Contracts\Model;

/**
 * Eine Buchung im Punktspiel.
 *
 * konto:  "kunde" (Punktekonto eines Kontakts) oder "verein" (Mannschaftskasse, contactId = Mitglied, vereinId = Kategorie)
 * art:    kauf | erstattung | willkommen | newsletter | verein | einloesen | verfall | korrektur | aktion
 * status: vorgemerkt (noch nicht freigeschaltet) | frei (zaehlt zum Stand) | storniert (zaehlt nicht)
 * ref:    eindeutiger Schluessel gegen Doppelbuchungen, z. B. "kauf:12345" oder "willkommen"
 */
class PunkteBuchung extends Model
{
    public $id = 0;
    public $konto = 'kunde';
    public $contactId = 0;
    public $vereinId = 0;
    public $art = '';
    public $punkte = 0;
    public $status = 'frei';
    public $orderId = 0;
    public $ref = '';
    public $betrag = 0.0;
    public $text = '';
    public $freiAb = '';
    public $createdAt = '';
    public $updatedAt = '';

    protected $primaryKeyFieldName = 'id';
    protected $primaryKeyFieldType = 'int';
    protected $autoIncrementPrimaryKey = true;

    public function getTableName(): string
    {
        return 'S39Staffel::PunkteBuchung';
    }
}
