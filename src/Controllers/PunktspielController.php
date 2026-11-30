<?php

namespace S39Staffel\Controllers;

use Plenty\Plugin\Controller;
use Plenty\Plugin\Http\Request;
use Plenty\Plugin\Http\Response;
use Plenty\Modules\Webshop\Contracts\ContactRepositoryContract;
use Plenty\Modules\Account\Contact\Models\Contact;
use S39Staffel\Services\PunktspielService;
use S39Staffel\Services\PunkteService;

/**
 * Punktspiel-Anmeldung mit Vereinswahl.
 * GET  /rest/s39staffel/punktspiel/vereine   Liste der Partnervereine [{id,name,img}] (oeffentlich)
 * GET  /rest/s39staffel/punktspiel           Status des angemeldeten Kunden
 * POST /rest/s39staffel/punktspiel           {verein: <Kategorie-ID>|"nicht", freitext, agb: 1}
 */
class PunktspielController extends Controller
{
    public function vereine(Request $request, Response $response, PunktspielService $service)
    {
        try {
            if ((string)$request->get('roh', '') === '1') {
                $list = $service->vereineRoh();
                return $response->json(['count' => count($list), 'vereine' => $list]);
            }
            $list = $service->vereine((string)$request->get('neu', '') === '1');
            return $response->json(['count' => count($list), 'vereine' => $list]);
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    public function show(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['angemeldetImShop' => false, 'modus' => $service->mode()]);
            }
            if ((string)$request->get('diag', '') === '1') {
                $d = $service->diag((int)$c->id);
                if (empty($d['error'])) {
                    $d['auftraege'] = pluginApp(PunkteService::class)->auftraege((int)$c->id);
                }
                return $response->json($d);
            }
            return $response->json(array_merge(['angemeldetImShop' => true], $service->status((int)$c->id, (int)$c->classId)));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['ok' => false, 'error' => 'Bitte zuerst anmelden.'], 401);
            }
            if ((string)$request->get('agb', '') !== '1') {
                return $response->json(['ok' => false, 'error' => 'Bitte die Teilnahmebedingungen bestätigen.'], 400);
            }
            $verein = (string)$request->get('verein', '');
            if ($verein === '') {
                return $response->json(['ok' => false, 'error' => 'Bitte einen Verein wählen.'], 400);
            }
            $out = $service->anmelden((int)$c->id, (int)$c->classId, $verein, (string)$request->get('freitext', ''));
            if (!empty($out['ok'])) {
                try {
                    pluginApp(PunkteService::class)->willkommen((int)$c->id);
                } catch (\Throwable $e) {
                }
            }
            return $response->json($out, $out['ok'] ? 200 : 403);
        } catch (\Throwable $e) {
            return $response->json(['ok' => false, 'error' => $e->getMessage()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/konto  Punktestand und Verlauf des angemeldeten Kunden */
    public function konto(Response $response, ContactRepositoryContract $contacts, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact)) {
                return $response->json(['angemeldetImShop' => false]);
            }
            $name = trim((string)$c->firstName . ' ' . (string)$c->lastName);
            return $response->json(array_merge(['angemeldetImShop' => true, 'kontaktId' => (int)$c->id, 'name' => $name], $punkte->konto((int)$c->id)));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** GET /rest/s39staffel/punktspiel/lauf  faellige Punkte freischalten (hoechstens alle 5 Minuten) */
    public function lauf(Response $response, PunkteService $punkte)
    {
        try {
            return $response->json($punkte->lauf());
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }

    /** POST /rest/s39staffel/punktspiel/testbuchung {orderId}  nur Testkontakte im Testmodus */
    public function testbuchung(Request $request, Response $response, ContactRepositoryContract $contacts, PunktspielService $service, PunkteService $punkte)
    {
        try {
            $c = $contacts->getContact();
            if (!($c instanceof Contact) || $service->mode() !== 'test' || !$service->allowed((int)$c->id)) {
                return $response->json(['error' => 'nur Testkontakt im Testmodus'], 403);
            }
            return $response->json($punkte->nachbuchen((int)$c->id, (int)$request->get('orderId', 0)));
        } catch (\Throwable $e) {
            return $response->json(['error' => $e->getMessage()], 500);
        }
    }
}
